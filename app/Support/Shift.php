<?php

namespace App\Support;

use Carbon\CarbonInterface;

final class Shift
{
    public static function all(): array
    {
        return config('yahata.shifts');
    }

    public static function get(int $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** Terima 1, "1", "shift1", "Shift 2", "all", null -> int|null */
    public static function normalize(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'all') {
            return null;
        }

        if (is_numeric($value)) {
            $id = (int) $value;
        } elseif (preg_match('/(\d+)/', (string) $value, $m)) {
            $id = (int) $m[1];
        } else {
            return null;
        }

        return isset(self::all()[$id]) ? $id : null;
    }

    public static function toMinutes(string $time): int
    {
        [$h, $m] = array_pad(array_map('intval', explode(':', $time)), 2, 0);

        return $h * 60 + $m;
    }

    /**
     * Shift ditentukan dari jam (waktu lokal app). null = di luar jadwal.
     *
     * ATURAN JAM TUMPANG TINDIH: bila satu jam masuk ke lebih dari satu shift (14:00-14:59,
     * Shift 1 masih berjalan dan Shift 2 sudah mulai), jam itu MILIK SHIFT 1. Ini terjadi karena
     * perulangan di bawah mengembalikan shift pertama (urutan config/yahata.php) yang cocok.
     * Jangan mengubah urutan shift di config tanpa memikirkan aturan ini.
     */
    public static function forDateTime(CarbonInterface $dt): ?int
    {
        $minute = $dt->hour * 60 + $dt->minute;

        foreach (self::all() as $id => $shift) {
            if ($minute >= self::toMinutes($shift['start']) && $minute < self::toMinutes($shift['end'])) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Rentang jam yang boleh dipakai CATATAN PRODUKSI satu shift ('H:i').
     * Awalnya sama dengan jadwal shift, tetapi dipangkas oleh shift yang lebih dulu bila jamnya
     * tumpang tindih: Shift 2 (14:00-23:00) hanya boleh mencatat produksi 15:00-23:00 karena
     * 14:00-15:00 milik Shift 1 (lihat aturan di forDateTime).
     *
     * @return array{start: string, end: string}|null null bila id shift tidak dikenal
     */
    public static function productionWindow(int $id): ?array
    {
        $shifts = self::all();

        if (! isset($shifts[$id])) {
            return null;
        }

        $start = self::toMinutes($shifts[$id]['start']);
        $end = self::toMinutes($shifts[$id]['end']);

        foreach ($shifts as $otherId => $other) {
            if ($otherId === $id) {
                break; // hanya shift yang lebih dulu yang memiliki jam tumpang tindih
            }

            $otherStart = self::toMinutes($other['start']);
            $otherEnd = self::toMinutes($other['end']);

            if ($otherEnd > $start && $otherStart < $end) {
                $start = max($start, $otherEnd);
            }
        }

        return [
            'start' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60),
            'end' => $shifts[$id]['end'],
        ];
    }

    public static function name(?int $id): string
    {
        return $id ? (self::get($id)['name'] ?? 'Di luar shift') : 'Di luar shift';
    }

    public static function schedule(?int $id): string
    {
        $s = $id ? self::get($id) : null;

        return $s ? "{$s['start']} - {$s['end']}" : '-';
    }
}