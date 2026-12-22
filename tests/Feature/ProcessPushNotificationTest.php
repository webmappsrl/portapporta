<?php

namespace Tests\Feature;

use App\Jobs\ProcessPushNotification;
use App\Models\PushNotification;
use App\Models\User;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * oc:9221 — il job non processa due volte la stessa notifica.
 */
class ProcessPushNotificationTest extends TestCase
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
    }

    private function notification(array $attributes = []): PushNotification
    {
        return PushNotification::withoutEvents(fn () => PushNotification::factory()->create([
            'company_id' => $this->company->id,
            'zone_ids' => [$this->zone->id],
            'title' => 'Test',
            'message' => 'Test message',
            'status' => false,
            ...$attributes,
        ]));
    }

    private function recipient(string $token): void
    {
        $user = $this->createUser(null, $this->company, ['fcm_token' => $token]);
        $this->createAddress($user, $this->zone);
    }

    public function test_skips_when_status_is_true_in_database()
    {
        $this->recipient('token-a');
        $notification = $this->notification();
        DB::table('push_notifications')->where('id', $notification->id)->update(['status' => true]);

        (new ProcessPushNotification($notification))->handle();

        Bus::assertNothingBatched();
    }

    public function test_skips_when_batch_status_is_not_empty_in_database()
    {
        $this->recipient('token-a');
        $notification = $this->notification();
        DB::table('push_notifications')->where('id', $notification->id)
            ->update(['batch_status' => json_encode(['success'])]);

        (new ProcessPushNotification($notification))->handle();

        Bus::assertNothingBatched();
    }

    public function test_skips_when_lock_is_held()
    {
        $this->recipient('token-a');
        $notification = $this->notification();
        $lock = Cache::lock("push-notification:{$notification->id}", 600);
        $this->assertTrue($lock->get());

        (new ProcessPushNotification($notification))->handle();

        Bus::assertNothingBatched();
        $lock->release();
    }

    public function test_zero_recipients_marks_completed()
    {
        $notification = $this->notification();

        (new ProcessPushNotification($notification))->handle();

        $notification->refresh();
        $this->assertTrue($notification->status);
        $this->assertSame([], $notification->batch_status);
        Bus::assertNothingBatched();
    }

    public function test_dispatches_one_batch_job_per_999_tokens()
    {
        $users = User::factory()->count(1000)->sequence(fn ($s) => ['fcm_token' => "token-{$s->index}"])
            ->create(['app_company_id' => $this->company->id]);
        DB::table('addresses')->insert($users->map(fn ($u) => [
            'user_id' => $u->id,
            'zone_id' => $this->zone->id,
            'address' => '123 Test Street',
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());
        $notification = $this->notification();

        (new ProcessPushNotification($notification))->handle();

        Bus::assertBatched(fn (PendingBatch $batch) => $batch->jobs->flatten()->count() === 2);
        $this->assertSame(['failed', 'failed'], $notification->fresh()->batch_status);
    }
}
