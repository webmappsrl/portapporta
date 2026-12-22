<?php

namespace Tests\Feature;

use App\Models\PushNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * oc:9221 — push:retry-failed non invia mai una notifica prima dell'orario programmato.
 */
class RetryFailedPushNotificationsTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $company;
    private $zone;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $user = $this->createUser(null, $this->company, ['fcm_token' => 'token-a']);
        $this->createAddress($user, $this->zone);
    }

    private function notification(int $scheduledInMinutes, array $attributes = []): PushNotification
    {
        return PushNotification::withoutEvents(fn () => PushNotification::factory()->create([
            'company_id' => $this->company->id,
            'zone_ids' => [$this->zone->id],
            'title' => 'Test',
            'message' => 'Test message',
            'status' => false,
            'schedule_date' => now()->addMinutes($scheduledInMinutes),
            ...$attributes,
        ]));
    }

    public function test_retries_past_notification()
    {
        $this->notification(-60 * 24);

        $this->artisan('push:retry-failed')->assertExitCode(0);

        Bus::assertBatchCount(1);
    }

    public function test_does_not_send_future_notification()
    {
        $this->notification(60 * 24 * 2);

        $this->artisan('push:retry-failed')->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_does_not_send_future_notification_by_id()
    {
        $future = $this->notification(60 * 24 * 2);

        $this->artisan('push:retry-failed', ['--id' => [$future->id]])->assertExitCode(0);

        Bus::assertNothingBatched();
    }

    public function test_does_not_resend_sent_notification_by_id()
    {
        $sent = $this->notification(-60, ['status' => true, 'batch_status' => ['success']]);

        $this->artisan('push:retry-failed', ['--id' => [$sent->id]])->assertExitCode(0);

        Bus::assertNothingBatched();
    }
}
