<?php

namespace App\Services;

use App\Services\Pos\Pos;
use App\Services\Pos\PosDb;

class StatisticsService
{
    public function __construct(private readonly PosDb $db, private readonly Pos $pos) {}

    /**
     * The stored general or Z report of a closed shift, built on the fly when none is stored.
     *
     * @param  array<string, mixed>  $shift
     * @return array<string, mixed>
     */
    public function shiftReport(array $shift, string $kind): array
    {
        $isZ = $kind === 'Z';
        $key = $isZ ? 'cashShift' : 'shift';
        foreach ($this->db->all($isZ ? 'zReports' : 'generalReports') as $report) {
            if (isset($report->{$key}->id) && $report->{$key}->id === ($shift['id'] ?? null)) {
                return json_decode(PosDb::encode(Pos::withoutId($report)), true);
            }
        }
        $object = PosDb::copy($shift);
        if ($isZ) {
            $general = $this->db->find('shifts', $object->shiftId ?? 0) ?? $object;
            $report = $this->pos->buildShiftReport($general, 'Z', $object);
        } else {
            $report = $this->pos->buildShiftReport($object, 'general');
        }

        return json_decode(PosDb::encode($report), true);
    }
}
