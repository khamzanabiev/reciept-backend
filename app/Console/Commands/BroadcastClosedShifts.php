<?php

namespace App\Console\Commands;

use App\Events\StatisticsUpdated;
use App\Services\StatisticsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('shifts:broadcast-closed')]
#[Description('Broadcast statistics for shifts that were closed since the last run')]
class BroadcastClosedShifts extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(StatisticsService $statistics): int
    {
        $rows = DB::table('api_shifts')
            ->where('status', 'closed')
            ->whereNull('broadcasted_at')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $kind = $row->kind === 'cash' ? 'Z' : 'general';
            $report = $statistics->shiftReport(json_decode($row->data, true), $kind);

            StatisticsUpdated::dispatch($row->id, $report);

            DB::table('api_shifts')->where('id', $row->id)->update(['broadcasted_at' => now()]);
        }

        return self::SUCCESS;
    }
}
