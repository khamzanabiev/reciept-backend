<?php

namespace Tests\Feature;

use App\Events\StatisticsUpdated;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class StatisticsBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_order_changes_do_not_broadcast_statistics(): void
    {
        Event::fake([StatisticsUpdated::class]);

        $this->withToken($this->tokenFor('1111'))
            ->postJson('/api/orders', ['tableId' => 5, 'guests' => 2])
            ->assertCreated();

        Event::assertNotDispatched(StatisticsUpdated::class);
    }

    public function test_closed_shift_and_cash_shift_are_broadcast_once_with_their_reports(): void
    {
        Event::fake([StatisticsUpdated::class]);
        $ownerToken = $this->tokenFor('9999');
        $this->withToken($ownerToken)->postJson('/api/shifts', ['startCash' => 100])->assertCreated();

        $this->artisan('shifts:broadcast-closed')->assertSuccessful();
        Event::assertNotDispatched(StatisticsUpdated::class);

        $this->withToken($ownerToken)->postJson('/api/shifts/current/close')->assertOk();

        $this->artisan('shifts:broadcast-closed')->assertSuccessful();
        $this->artisan('shifts:broadcast-closed')->assertSuccessful();

        Event::assertDispatchedTimes(StatisticsUpdated::class, 2);
        Event::assertDispatched(StatisticsUpdated::class, function (StatisticsUpdated $event): bool {
            return $event->report['kind'] === 'general'
                && $event->report['shift']['status'] === 'closed'
                && $event->report['cashIn'] === 100.0;
        });
        Event::assertDispatched(StatisticsUpdated::class, fn (StatisticsUpdated $event): bool => $event->report['kind'] === 'Z');
        $this->assertSame(0, DB::table('api_shifts')->whereNull('broadcasted_at')->count());
    }

    public function test_event_broadcasts_report_on_statistics_channel(): void
    {
        $event = new StatisticsUpdated(1, ['kind' => 'general', 'revenue' => 700.0]);

        $this->assertEquals([new PrivateChannel('statistics')], $event->broadcastOn());
        $this->assertSame('statistics.updated', $event->broadcastAs());
        $this->assertSame(['kind' => 'general', 'revenue' => 700.0], $event->broadcastWith());
    }

    public function test_command_is_scheduled_every_five_seconds(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains($event->command, 'shifts:broadcast-closed'));

        $this->assertNotNull($event);
        $this->assertSame(5, $event->repeatSeconds);
    }

    public function test_only_users_with_reports_right_can_join_statistics_channel(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        require base_path('routes/channels.php');

        $payload = ['channel_name' => 'private-statistics', 'socket_id' => '1234.5678'];

        $this->postJson('/api/broadcasting/auth', $payload)->assertUnauthorized();

        $this->withToken($this->tokenFor('1111'))
            ->postJson('/api/broadcasting/auth', $payload)
            ->assertForbidden();
        $this->forgetAuthenticatedUser();

        $this->withToken($this->tokenFor('3333'))
            ->postJson('/api/broadcasting/auth', $payload)
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    private function tokenFor(string $pin): string
    {
        $token = $this->postJson('/api/auth/pin', ['pin' => $pin])->json('token');
        $this->forgetAuthenticatedUser();

        return $token;
    }

    private function forgetAuthenticatedUser(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
