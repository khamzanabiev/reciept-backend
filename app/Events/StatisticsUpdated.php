<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pushes the report of a closed shift to the "statistics" private channel.
 *
 * Broadcast synchronously so that a failed delivery throws and the shift
 * stays unmarked, to be retried on the next scheduler tick.
 */
class StatisticsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const CHANNEL = 'statistics';

    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        public readonly int $shiftRowId,
        public readonly array $report,
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(self::CHANNEL),
        ];
    }

    public function broadcastAs(): string
    {
        return 'statistics.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->report;
    }
}
