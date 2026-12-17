<?php

namespace App\Http\Controllers\Concerns;

use App\Support\Shift;
use Carbon\Carbon;
use Illuminate\Http\Request;

trait ParsesFilters
{
    /** Query string -> filter bersih. Nilai kosong / "all" dianggap tidak ada filter. */
    protected function filters(Request $request): array
    {
        $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'startDate' => ['nullable', 'date_format:Y-m-d'],
            'endDate' => ['nullable', 'date_format:Y-m-d'],
            'shift' => ['nullable', 'string', 'max:20'],
            'machine' => ['nullable', 'string', 'max:100'],
            'partNumber' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:all,active,finished'],
        ]);

        $clean = function (string $key) use ($request) {
            $value = $request->query($key);

            return in_array($value, [null, '', 'all'], true) ? null : $value;
        };

        $filters = [
            'date' => $clean('date'),
            'startDate' => $clean('startDate'),
            'endDate' => $clean('endDate'),
            'shift' => Shift::normalize($request->query('shift')),
            'machine' => $clean('machine'),
            'partNumber' => $clean('partNumber'),
            'status' => $clean('status'),
        ];

        // Riwayat yang tidak diberi rentang dibatasi agar pemanggilan API yang lupa
        // filter tidak memuat seluruh tabel. Frontend normal masih mengirim filter.
        if (! $filters['date']) {
            if (! $filters['startDate'] && ! $filters['endDate']) {
                $filters['startDate'] = now()->subDays(30)->toDateString();
                $filters['endDate'] = now()->toDateString();
            } elseif ($filters['startDate'] && ! $filters['endDate']) {
                $filters['endDate'] = now()->toDateString();
            } elseif (! $filters['startDate'] && $filters['endDate']) {
                $filters['startDate'] = Carbon::parse($filters['endDate'])->subDays(30)->toDateString();
            }
        }

        return $filters;
    }
}