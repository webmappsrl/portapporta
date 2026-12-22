<?php

namespace Tests\Feature;

use App\Models\PushNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * oc:9221 — push:monitor recupera le notifiche non partite fra 60 e 10 minuti fa.
 */
class MonitorPushNotificationsTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $company;
    private $zone;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-22 18:30:00', 'Europe/Rome'));
        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $user = $this->createUser(null, $this->company, ['fcm_token' => 'token-a']);
        $this->createAddress($user, $this->zone);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scheduledMinutesAgo(?int $minutes, array $attributes = []): PushNotification
    {
        return PushNotification::withoutEvents(fn () => PushNotification::factory()->create([
            'company_id' => $this->company->id,
            'zone_ids' => [$this->zone->id],
            'title' => 'Test',
            'message' => 'Test message',
            'status' => false,
            'schedule_date' => $minutes === null ? null : now()->subMinutes($minutes),
            ...$attributes,
        ]));
    }

    public function test_recovers_notification_scheduled_30_minutes_ago()
    {
        $this->scheduledMinutesAgo(30);

        $this->artisan('push:monitor')->assertExitCode(0);

        Bus::assertBatchCount(1);
    }

    public function test_ignores_notification_scheduled_5_minutes_ago()
    {
        $this->scheduledMinutesAgo(5);

        $this->artisan('push:monitor')->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_ignores_notification_scheduled_61_minutes_ago()
    {
        $this->scheduledMinutesAgo(61);

        $this->artisan('push:monitor')->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_treats_null_status_as_not_sent()
    {
        $this->scheduledMinutesAgo(30, ['status' => null]);

        $this->artisan('push:monitor')->assertExitCode(0);

        Bus::assertBatchCount(1);
    }

    public function test_ignores_null_schedule_date()
    {
        $this->scheduledMinutesAgo(null, ['created_at' => now()->subMinutes(30)]);

        $this->artisan('push:monitor')->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_ignores_notification_already_sent()
    {
        $this->scheduledMinutesAgo(30, ['status' => true, 'batch_status' => ['success']]);

        $this->artisan('push:monitor')->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_logs_error_once_for_expired_notification()
    {
        $expired = $this->scheduledMinutesAgo(60, ['schedule_date' => now()->subSeconds(3630)]);
        $this->scheduledMinutesAgo(30);
        $this->scheduledMinutesAgo(62);
        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();

        $this->artisan('push:monitor')->assertExitCode(0);

        Log::shouldHaveReceived('error')->once()
            ->withArgs(fn ($message) => str_contains($message, (string) $expired->id));
    }

    public function test_dry_run_sends_nothing()
    {
        $this->scheduledMinutesAgo(30);

        $this->artisan('push:monitor', ['--dry-run' => true])->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_monitor_is_scheduled_every_minute()
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'push:monitor'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }
}
