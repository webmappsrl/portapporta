<?php

namespace Tests\Feature;

use App\Models\PushNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * oc:9221 — selezione dei destinatari di una notifica push.
 */
class PushNotificationRecipientsTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $company;
    private $zoneIn;
    private $zoneOut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->zoneIn = $this->createZone($this->company);
        $this->zoneOut = $this->createZone($this->company);
    }

    private function notification(?array $zoneIds): PushNotification
    {
        return PushNotification::withoutEvents(fn () => PushNotification::factory()->create([
            'company_id' => $this->company->id,
            'zone_ids' => $zoneIds,
            'title' => 'Test',
            'message' => 'Test message',
            'status' => false,
        ]));
    }

    private function appUser(?string $token, $company = null)
    {
        return $this->createUser(null, $company ?? $this->company, ['fcm_token' => $token]);
    }

    public function test_user_with_one_address_in_zone_receives()
    {
        $user = $this->appUser('token-a');
        $this->createAddress($user, $this->zoneOut);
        $this->createAddress($user, $this->zoneIn);

        $this->assertSame(['token-a'], $this->notification([$this->zoneIn->id])->recipientTokens());
    }

    public function test_user_without_address_in_zone_is_excluded()
    {
        $user = $this->appUser('token-a');
        $this->createAddress($user, $this->zoneOut);
        $this->appUser('token-no-address');

        $this->assertSame([], $this->notification([$this->zoneIn->id])->recipientTokens());
    }

    public function test_user_without_token_or_of_other_company_is_excluded()
    {
        $this->createAddress($this->appUser(null), $this->zoneIn);
        $otherCompany = $this->createCompany();
        $this->createAddress($this->appUser('token-other', $otherCompany), $this->zoneIn);

        $this->assertSame([], $this->notification([$this->zoneIn->id])->recipientTokens());
    }

    public function test_user_with_two_addresses_in_zone_appears_once()
    {
        $user = $this->appUser('token-a');
        $this->createAddress($user, $this->zoneIn);
        $this->createAddress($user, $this->zoneIn);

        $this->assertSame(['token-a'], $this->notification([$this->zoneIn->id])->recipientTokens());
    }

    public function test_duplicate_token_appears_once()
    {
        $this->createAddress($this->appUser('shared-token'), $this->zoneIn);
        $this->createAddress($this->appUser('shared-token'), $this->zoneIn);

        $tokens = $this->notification([$this->zoneIn->id])->recipientTokens();

        $this->assertSame(['shared-token'], $tokens);
    }

    public function test_string_zone_ids_select_same_users()
    {
        $this->createAddress($this->appUser('token-a'), $this->zoneIn);
        $this->createAddress($this->appUser('token-b'), $this->zoneOut);

        $asInt = $this->notification([$this->zoneIn->id])->recipientTokens();
        $asString = $this->notification([(string) $this->zoneIn->id])->recipientTokens();

        $this->assertSame(['token-a'], $asInt);
        $this->assertSame($asInt, $asString);
    }

    public function test_empty_zone_ids_returns_empty_array()
    {
        $this->createAddress($this->appUser('token-a'), $this->zoneIn);

        $this->assertSame([], $this->notification([])->recipientTokens());
        $this->assertSame([], $this->notification(null)->recipientTokens());
    }

    public function test_query_count_does_not_grow_with_users()
    {
        $notification = $this->notification([$this->zoneIn->id]);

        $countQueries = function () use ($notification) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $notification->recipientTokens();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        for ($i = 0; $i < 2; $i++) {
            $this->createAddress($this->appUser("token-$i"), $this->zoneIn);
        }
        $withTwo = $countQueries();

        for ($i = 2; $i < 20; $i++) {
            $this->createAddress($this->appUser("token-$i"), $this->zoneIn);
        }
        $withTwenty = $countQueries();

        $this->assertSame($withTwo, $withTwenty);
    }
}
