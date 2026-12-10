<?php

namespace Tests\Feature\Nova;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\TrashType;
use App\Models\UserType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Action Nova «Duplica calendario» sulla Resource Calendar (oc:9119).
 */
class CalendarDuplicateActionTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private const ACTION_URI = '/nova-api/calendars/action?action=calendar-duplicate-action';

    private $company;
    private $zone;
    private $targetZone;
    private $userType;
    private $admin;
    private Calendar $source;

    private $otherCompany;
    private $otherZone;
    private $otherUserType;
    private Calendar $otherCalendar;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('company_admin', 'web');

        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $this->targetZone = $this->createZone($this->company);
        $this->userType = UserType::factory()->create(['company_id' => $this->company->id]);
        $this->source = $this->createCalendarWithItems($this->zone, $this->userType, $this->company, 2, '2026-06-29', '2026-08-30');

        $this->otherCompany = $this->createCompany();
        $this->otherZone = $this->createZone($this->otherCompany);
        $this->otherUserType = UserType::factory()->create(['company_id' => $this->otherCompany->id]);
        $this->otherCalendar = $this->createCalendarWithItems($this->otherZone, $this->otherUserType, $this->otherCompany, 1, '2026-06-29', '2026-08-30');

        $this->admin = $this->createUser($this->zone, $this->company, ['admin_company_id' => $this->company->id]);
        $this->admin->assignRole('company_admin');
    }

    public function test_action_is_listed_on_detail_and_on_table_row(): void
    {
        $detail = $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?resourceId={$this->source->id}&display=detail")
            ->assertOk();
        $this->assertNotNull($this->findAction($detail->json('actions')));

        $index = $this->actingAs($this->admin)->getJson('/nova-api/calendars')->assertOk();
        $row = collect($index->json('resources'))->firstWhere('id.value', $this->source->id);
        $this->assertNotNull($row);
        $this->assertNotNull($this->findAction($row['actions']));
    }

    public function test_modal_fields_are_prefilled_and_limited_to_the_company(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?resourceId={$this->source->id}&display=detail")
            ->assertOk();
        $fields = collect($this->findAction($response->json('actions'))['fields'])->keyBy('attribute');

        $this->assertSame($this->source->name, $fields['name']['value']);
        $this->assertEquals($this->zone->id, $fields['zone_id']['value']);
        $this->assertEquals($this->userType->id, $fields['user_type_id']['value']);
        $this->assertSame('2026-06-29', $fields['start_date']['value']);
        $this->assertSame('2026-08-30', $fields['stop_date']['value']);

        $zoneIds = collect($fields['zone_id']['options'])->pluck('value')->all();
        $this->assertContains($this->targetZone->id, $zoneIds);
        $this->assertNotContains($this->otherZone->id, $zoneIds);

        $userTypeIds = collect($fields['user_type_id']['options'])->pluck('value')->all();
        $this->assertContains($this->userType->id, $userTypeIds);
        $this->assertNotContains($this->otherUserType->id, $userTypeIds);
    }

    public function test_running_the_action_creates_the_copy_and_visits_it(): void
    {
        $response = $this->runAction($this->source, ['zone_id' => $this->targetZone->id, 'name' => 'Copia balneare'])
            ->assertOk();

        $copy = Calendar::where('name', 'Copia balneare')->sole();
        $this->assertSame('/resources/calendars/' . $copy->id, $response->json('visit.path'));
        $this->assertSame($this->targetZone->id, $copy->zone_id);
        $this->assertSame($this->company->id, $copy->company_id);
        $this->assertSame(2, $copy->calendarItems()->count());
    }

    public function test_overlap_creates_the_copy_and_names_the_conflicts(): void
    {
        $conflict = $this->createCalendarWithItems($this->targetZone, $this->userType, $this->company, 1, '2026-08-30', '2026-09-30');

        $response = $this->runAction($this->source, ['zone_id' => $this->targetZone->id, 'name' => 'Copia sovrapposta'])
            ->assertOk();

        $copy = Calendar::where('name', 'Copia sovrapposta')->sole();
        $this->assertSame(2, $copy->calendarItems()->count());
        $this->assertSame('/resources/calendars/' . $copy->id, $response->json('visit.path'));
        $this->assertStringContainsString("#{$copy->id}", $response->json('danger'));
        $this->assertStringContainsString('si sovrappone', $response->json('danger'));
        $this->assertStringContainsString("(#{$conflict->id})", $response->json('danger'));
    }

    public function test_identical_copy_is_blocked(): void
    {
        $calendarsBefore = Calendar::count();

        $response = $this->runAction($this->source, [])->assertOk();

        $this->assertSame(
            'La copia ha la stessa zona, lo stesso tipo di utenza e le stesse date dell\'originale: cambia almeno uno di questi valori.',
            $response->json('danger')
        );
        $this->assertSame($calendarsBefore, Calendar::count());
    }

    public function test_copy_with_only_a_new_name_is_blocked(): void
    {
        $calendarsBefore = Calendar::count();

        $response = $this->runAction($this->source, ['name' => 'Copia solo rinominata'])->assertOk();

        $this->assertSame(
            'La copia ha la stessa zona, lo stesso tipo di utenza e le stesse date dell\'originale: cambia almeno uno di questi valori.',
            $response->json('danger')
        );
        $this->assertSame($calendarsBefore, Calendar::count());
    }

    public function test_action_is_offered_on_the_index_toolbar_only_for_a_single_selected_calendar(): void
    {
        $second = $this->createCalendarWithItems($this->targetZone, $this->userType, $this->company, 1, '2026-06-29', '2026-08-30');

        $single = $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?display=index&resources[]={$this->source->id}")
            ->assertOk();
        $this->assertNotNull($this->findAction($single->json('actions')));

        $two = $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?display=index&resources[]={$this->source->id}&resources[]={$second->id}")
            ->assertOk();
        $this->assertNull($this->findAction($two->json('actions')));
    }

    public function test_index_reads_the_zone_and_user_type_options_once(): void
    {
        $this->createCalendarWithItems($this->targetZone, $this->userType, $this->company, 1, '2026-06-29', '2026-08-30');
        $this->createCalendarWithItems($this->targetZone, $this->userType, $this->company, 1, '2026-09-01', '2026-09-30');

        $optionQueries = [];
        DB::listen(function ($query) use (&$optionQueries) {
            if (preg_match('/from "(zones|user_types)" where "company_id" = \? order by/', $query->sql, $match)) {
                $optionQueries[] = $match[1];
            }
        });

        $index = $this->actingAs($this->admin)->getJson('/nova-api/calendars')->assertOk();

        $this->assertCount(3, $index->json('resources'));
        $this->assertSame(['zones', 'user_types'], $optionQueries);
    }

    public function test_other_company_calendar_is_not_duplicated(): void
    {
        $calendarsBefore = Calendar::count();

        $response = $this->runAction($this->otherCalendar, ['zone_id' => $this->targetZone->id, 'name' => 'Copia di altri'])
            ->assertOk();

        $this->assertSame(__('Sorry! You are not authorized to perform this action.'), $response->json('danger'));
        $this->assertNull($response->json('visit'));
        $this->assertSame($calendarsBefore, Calendar::count());
        $this->assertFalse(Calendar::where('name', 'Copia di altri')->exists());
    }

    public function test_action_is_not_offered_on_another_company_calendar(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?resourceId={$this->otherCalendar->id}&display=detail")
            ->assertOk();

        $this->assertNull($this->findAction($response->json('actions')));
    }

    public function test_stop_date_before_start_date_is_rejected(): void
    {
        $calendarsBefore = Calendar::count();

        $this->runAction($this->source, [
            'zone_id' => $this->targetZone->id,
            'start_date' => '2026-08-30',
            'stop_date' => '2026-06-29',
        ])->assertStatus(422)->assertJsonValidationErrors(['stop_date']);

        $this->assertSame($calendarsBefore, Calendar::count());
    }

    public function test_zone_and_user_type_of_another_company_are_rejected(): void
    {
        $calendarsBefore = Calendar::count();

        $this->runAction($this->source, [
            'zone_id' => $this->otherZone->id,
            'user_type_id' => $this->otherUserType->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['zone_id', 'user_type_id']);

        $this->assertSame($calendarsBefore, Calendar::count());
    }

    public function test_action_name_is_italian(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?resourceId={$this->source->id}&display=detail")
            ->assertOk();

        $this->assertSame('Duplica calendario', $this->findAction($response->json('actions'))['name']);
    }

    private function runAction(Calendar $calendar, array $overrides)
    {
        return $this->actingAs($this->admin)->postJson(self::ACTION_URI, array_merge([
            'resources' => (string) $calendar->id,
            'name' => $this->source->name,
            'zone_id' => $this->source->zone_id,
            'user_type_id' => $this->source->user_type_id,
            'start_date' => '2026-06-29',
            'stop_date' => '2026-08-30',
        ], $overrides));
    }

    private function findAction(array $actions): ?array
    {
        return collect($actions)->firstWhere('uriKey', 'calendar-duplicate-action');
    }

    private function createCalendarWithItems($zone, $userType, $company, int $items, string $start, string $stop): Calendar
    {
        $calendar = Calendar::factory()->create([
            'name' => 'Marina di Pietrasanta (UD) Pietrasanta - Alta Stagione (Luglio, Agosto)',
            'zone_id' => $zone->id,
            'user_type_id' => $userType->id,
            'company_id' => $company->id,
            'start_date' => $start,
            'stop_date' => $stop,
        ]);

        for ($day = 1; $day <= $items; $day++) {
            $item = CalendarItem::factory()->create([
                'calendar_id' => $calendar->id,
                'day_of_week' => $day,
                'frequency' => 'weekly',
                'start_time' => '08:00',
                'stop_time' => '12:00',
            ]);
            $item->trashTypes()->attach(TrashType::factory()->create(['company_id' => $company->id])->id);
        }

        return $calendar;
    }
}
