<?php

namespace App\Services\Production;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shift aktif & folder file (DAY / NIGHT) berdasarkan jam kerja (work_hours).
 */
class ShiftResolver
{
    // shift_id => nama folder di server pokayoke / kanban
    private const FOLDERS = [1 => 'DAY', 2 => 'NIGHT'];

    private ?array $shifts = null;      // cache per instance

    /** Daftar shift urut jam mulai: [id, start (jam ke-1)] */
    private function load(): array
    {
        if ($this->shifts !== null) {
            return $this->shifts;
        }

        return $this->shifts = DB::table('work_hours')
            ->orderBy('shift_id')
            ->orderBy('hour_number')
            ->get()
            ->groupBy('shift_id')
            ->map(fn ($rows) => [
                'id'    => (int) $rows->first()->shift_id,
                'start' => $rows->first()->time_start,   // jam ke-1
            ])
            ->sortBy('start')
            ->values()
            ->all();
    }

    /**
     * Shift aktif saat $now. Return: [id, folder, folder_date] atau null.
     */
    public function current(Carbon $now): ?array
    {
        $time   = $now->format('H:i:s');
        $shifts = $this->load();
        $count  = count($shifts);

        foreach ($shifts as $i => $shift) {
            // 1. Range shift: start s/d start shift berikutnya (wrap ke shift pertama)
            $from = $shift['start'];
            $to   = $shifts[($i + 1) % $count]['start'];

            $overnight = $from > $to;

            // 2. Cek jam masuk range (support lewat tengah malam)
            $inShift = $overnight
                ? ($time >= $from || $time < $to)
                : ($time >= $from && $time < $to);

            if (!$inShift) {
                continue;
            }

            // 3. Lewat tengah malam → folder_date = kemarin
            return [
                'id'          => $shift['id'],
                'folder'      => self::FOLDERS[$shift['id']] ?? null,
                'folder_date' => ($overnight && $time < $to)
                    ? $now->copy()->subDay()
                    : $now->copy(),
            ];
        }

        return null;
    }

    /** Awal hari kerja (jam ke-1 shift pertama, mis. 07:35), batas +1 hari time_in / time_out */
    public function workdayStart(): string
    {
        return $this->load()[0]['start'];
    }

    /**
     * Tanggal asli dari jam scan di file shift.
     *  - DAY   : selalu tanggal folder (termasuk scan sedikit sebelum jam kerja, mis. 07:32)
     *  - NIGHT : jam < 12:00 → +1 hari; sore / malam → tanggal folder
     */
    public function resolveDate(Carbon $folderDate, string $folder, string $time): Carbon
    {
        $date = $folderDate->copy();

        if ($folder === self::FOLDERS[2] && $time < '12:00:00') {
            $date->addDay();
        }

        return $date;
    }
}