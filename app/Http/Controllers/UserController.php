<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Models\AccountAuditLog;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $like = '%' . addcslashes($search, '%_\\') . '%';

        $users = User::query()
            ->when($search !== '', fn ($q) => $q->where(
                fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(nik) LIKE ?', [$like])
            ))
            ->when($request->query('role'), fn ($q, $v) => $q->where('role', $v))
            ->when($request->filled('isActive'), fn ($q) => $q->where('is_active', $request->boolean('isActive')))
            ->orderBy('name')
            ->get();

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $role = $request->input('role');
        $password = $role === 'admin'
            ? $request->input('password')
            : Str::random(64);

        $user = DB::transaction(function () use ($request, $role, $password) {
            $user = User::create([
                'nik' => $request->input('nik'),
                'name' => $request->input('name'),
                'username' => $request->input('username'),
                'email' => $request->input('email'),
                'role' => $role,
                'is_active' => $request->boolean('isActive', true),
                'password' => $password, // di-hash oleh cast
            ]);

            $this->audit($request, $user, 'created', [
                'role' => $role,
                'isActive' => $user->is_active,
            ]);

            return $user;
        });

        return (new UserResource($user))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(User $user): UserResource
    {
        return new UserResource($user);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse|UserResource
    {
        if ($request->user()->is($user)
            && ($request->input('role') !== $user->role || ! $request->boolean('isActive'))) {
            return response()->json([
                'message' => 'Anda tidak dapat mengubah role atau menonaktifkan akun Anda sendiri.',
            ], 422);
        }

        // NIK = master ID. Boleh diisi bila masih kosong, tapi tidak boleh diubah/dikosongkan setelah terisi.
        $nik = $request->input('nik');

        if ($user->nik !== null
            && $request->exists('nik')
            && ($nik === null || trim((string) $nik) === '')) {
            return response()->json([
                'message' => 'NIK sudah terisi dan tidak dapat dikosongkan.',
                'errors' => ['nik' => ['NIK sudah terisi dan tidak dapat dikosongkan.']],
            ], 422);
        }

        if ($user->nik !== null && $nik !== null && $nik !== $user->nik) {
            return response()->json([
                'message' => 'NIK sudah terisi dan tidak dapat diubah.',
                'errors' => ['nik' => ['NIK sudah terisi dan tidak dapat diubah.']],
            ], 422);
        }

        $before = $user->only(['nik', 'name', 'username', 'email', 'role', 'is_active']);
        $before['is_active'] = (bool) $before['is_active'];

        $user = DB::transaction(function () use ($request, $user, $nik, $before) {
            $user->update([
                'nik' => $user->nik ?? $nik,
                'name' => $request->input('name'),
                'username' => $request->input('username'),
                'email' => $request->input('email'),
                'role' => $request->input('role'),
                'is_active' => $request->boolean('isActive'),
            ]);

            $changes = [];
            $after = $user->only(['nik', 'name', 'username', 'email', 'role', 'is_active']);
            $after['is_active'] = (bool) $after['is_active'];

            foreach (['nik', 'name', 'username', 'email', 'role', 'is_active'] as $field) {
                $old = $field === 'is_active' ? (bool) $before[$field] : $before[$field];
                $new = $field === 'is_active' ? (bool) $after[$field] : $after[$field];
                if ($old != $new) {
                    $changes[$field] = ['from' => $old, 'to' => $new];
                }
            }

            $action = 'updated';
            if (isset($changes['is_active'])) {
                $action = $changes['is_active']['to'] === false ? 'deactivated' : 'activated';
            } elseif (isset($changes['role'])) {
                $action = 'role_changed';
            }

            // akun dinonaktifkan -> langsung putuskan semua sesi
            if (! $user->is_active) {
                $user->tokens()->delete();
            }

            $this->audit($request, $user, $action, $changes);

            return $user;
        });

        return new UserResource($user);
    }

    // Reset password oleh admin
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'newPassword' => ['required', 'string', Password::min(8)->letters()->numbers()],
        ]);

        DB::transaction(function () use ($request, $user, $data) {
            $user->update(['password' => $data['newPassword']]); // di-hash oleh cast
            $user->tokens()->delete();
            $this->audit($request, $user, 'password_reset', []);
        });

        return response()->json(['message' => 'Password berhasil direset.']);
    }

    public function destroy(Request $request, User $user): JsonResponse|Response
    {
        if ($request->user()->is($user)) {
            return response()->json(['message' => 'Anda tidak dapat menghapus akun Anda sendiri.'], 422);
        }

        DB::transaction(function () use ($request, $user) {
            $user->tokens()->delete();
            $this->audit($request, $user, 'deleted', [
                'username' => $user->username,
                'role' => $user->role,
            ]);
            $user->delete();
        });

        return response()->noContent();
    }

    private function audit(Request $request, User $target, string $action, array $details): void
    {
        AccountAuditLog::create([
            'actor_id' => $request->user()?->id,
            'target_id' => $target->id,
            'action' => $action,
            'details' => $details,
            'ip_address' => $request->ip(),
        ]);
    }
}