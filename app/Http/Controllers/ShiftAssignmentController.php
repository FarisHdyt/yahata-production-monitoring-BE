<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ParsesFilters;
use App\Http\Requests\BulkShiftAssignmentRequest;
use App\Http\Requests\ShiftAssignmentRequest;
use App\Http\Resources\ShiftAssignmentResource;
use App\Models\Machine;
use App\Models\ShiftAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ShiftAssignmentController extends Controller
{
    use ParsesFilters;

    public function index(Request $request)
    {
        $f = $this->filters($request);

        // Urutan dilakukan di SQL (join machines). Sebelumnya sortBy() di Collection ~4 detik untuk ~9 ribu baris.
        $assignments = ShiftAssignment::with('machine')
            ->select('shift_assignments.*')
            ->join('machines', 'machines.id', '=', 'shift_assignments.machine_id')
            ->filter($f)
            ->orderByDesc('shift_assignments.date')
            ->orderBy('machines.name')
            ->orderBy('shift_assignments.shift')
            ->get();

        // Kartu statistik di frontend = penugasan pada tanggal tertentu (default hari ini), lintas shift
        $statsDate = $f['date'] ?? now()->toDateString();
        $day = ShiftAssignment::whereDate('date', $statsDate)->get();
        $totalMachines = Machine::count();
        $assigned = $day->pluck('machine_id')->unique()->count();

        return ShiftAssignmentResource::collection($assignments)->additional([
            'summary' => [
                'date' => $statsDate,
                'filteredCount' => $assignments->count(),
                'shift1Count' => $day->where('shift', 1)->count(),
                'shift2Count' => $day->where('shift', 2)->count(),
                'totalMachines' => $totalMachines,
                'assignedMachines' => $assigned,
                'unassignedMachines' => $totalMachines - $assigned,
                'totalAssignments' => $day->count(),
            ],
        ]);
    }

    public function store(ShiftAssignmentRequest $request)
    {
        $assignment = ShiftAssignment::create($this->payload($request));

        return (new ShiftAssignmentResource($assignment->load('machine')))
            ->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(ShiftAssignment $assignment)
    {
        return new ShiftAssignmentResource($assignment->load('machine'));
    }

    public function update(ShiftAssignmentRequest $request, ShiftAssignment $assignment)
    {
        $assignment->update($this->payload($request));

        return new ShiftAssignmentResource($assignment->load('machine'));
    }

    public function destroy(ShiftAssignment $assignment)
    {
        $assignment->delete();

        return response()->noContent();
    }

    public function bulkUpsert(BulkShiftAssignmentRequest $request)
    {
        $date = $request->input('date');
        $shift = (int) $request->input('shift');
        $items = collect($request->input('assignments', []));

        $containsDeletion = $items->contains(
            fn ($item) => trim((string) ($item['pic'] ?? '')) === ''
        );

        if ($containsDeletion && $request->user()->role !== 'admin') {
            return response()->json([
                'message' => 'Hanya admin yang dapat menghapus penugasan PIC.',
            ], 403);
        }

        $machineIds = Machine::whereIn('name', $items->pluck('machine')->filter()->unique()->values())->pluck('id', 'name');

        $saved = [];
        foreach ($items as $item) {
            $machineName = $item['machine'] ?? null;
            $machineId = $machineName ? ($machineIds[$machineName] ?? null) : null;
            if (! $machineId) {
                continue;
            }

            $pic = trim((string) ($item['pic'] ?? ''));
            $notes = isset($item['notes']) ? (string) $item['notes'] : null;

            if ($pic === '') {
                ShiftAssignment::whereDate('date', $date)
                    ->where('shift', $shift)
                    ->where('machine_id', $machineId)
                    ->delete();
                continue;
            }

            $assignment = ShiftAssignment::updateOrCreate(
                [
                    'date' => $date,
                    'shift' => $shift,
                    'machine_id' => $machineId,
                ],
                [
                    'pic' => $pic,
                    'notes' => $notes,
                ]
            );

            $saved[] = $assignment->load('machine');
        }

        $assignments = ShiftAssignment::with('machine')
            ->whereDate('date', $date)
            ->where('shift', $shift)
            ->get()
            ->sortBy('machine.name')
            ->values();

        return ShiftAssignmentResource::collection($assignments)->additional([
            'meta' => [
                'savedCount' => count($saved),
                'date' => $date,
                'shift' => $shift,
            ],
        ]);
    }

    private function payload(ShiftAssignmentRequest $request): array
    {
        return [
            'date' => $request->input('date'),
            'shift' => (int) $request->input('shift'),
            'machine_id' => Machine::where('name', $request->input('machine'))->value('id'),
            'pic' => $request->input('pic'),
            'notes' => $request->input('notes'),
        ];
    }
}