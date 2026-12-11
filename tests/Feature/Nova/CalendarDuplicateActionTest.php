<?php

namespace Tests\Feature\Nova;

use App\Models\Calendar;
use App\Models\TrashType;
use App\Models\UserType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Action Nova «Duplica calendario» sulla Resource Calendar (oc:9119).
 */
class CalendarDuplicateActionTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private const URI_KEY = 'calendar-duplicate-action';
    private const ACTION_URI = '/nova-api/calendars/action?action=' . self::URI_KEY;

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

        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $this->targetZone = $this->createZone($this->company);
        $this->userType = UserType::factory()->create(['company_id' => $this->company->id]);
        $this->source = $this->createCalendarWithItems($this->company, $this->zone, $this->userType, items: 2);

        $this->otherCompany = $this->createCompany();
        $this->otherZone = $this->createZone($this->otherCompany);
        $this->otherUserType = UserType::factory()->create(['company_id' => $this->otherCompany->id]);
        $this->otherCalendar = $this->createCalendarWithItems($this->otherCompany, $this->otherZone, $this->otherUserType);

        $this->admin = $this->createCompanyAdmin($this->zone, $this->company);
    }

    public function test_action_is_listed_on_detail_and_on_table_row(): void
    {
        $this->assertNotNull($this->findAction($this->detailActions($this->source)));

        $index = $this->actingAs($this->admin)->getJson('/nova-api/calendars')->assertOk();
        $row = collect($index->json('resources'))->firstWhere('id.value', $this->source->id);
        $this->assertNotNull($row);
        $this->assertNotNull($this->findAction($row['actions']));
    }

    public function test_modal_fields_are_prefilled_and_limited_to_the_company(): void
    {
        $fields = collect($this->findAction($this->detailActions($this->source))['fields'])->keyBy('attribute');

        $this->assertSame($this->source->name, $fields['name']['value']);
        $this->assertEquals($this->zone->id, $fields['zone_id']['value']);
        $this->assertEquals($this->userType->id, $fields['user_type_id']['value']);
        $this->assertSame(self::SEASON_START, $fields['start_date']['value']);
        $this->assertSame(self::SEASON_STOP, $fields['stop_date']['value']);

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
        $this->assertNull($response->json('danger'));
        $this->assertSame($this->targetZone->id, $copy->zone_id);
        $this->assertSame($this->company->id, $copy->company_id);
        $this->assertSame(2, $copy->calendarItems()->count());
    }

    public function test_overlap_creates_the_copy_and_names_the_conflicts(): void
    {
        $conflict = $this->createCalendarWithItems($this->company, $this->targetZone, $this->userType, [
            'start_date' => self::SEASON_STOP,
            'stop_date' => '2026-09-30',
        ]);

        $response = $this->runAction($this->source, ['zone_id' => $this->targetZone->id, 'name' => 'Copia sovrapposta'])
            ->assertOk();

        $copy = Calendar::where('name', 'Copia sovrapposta')->sole();
        $this->assertSame(2, $copy->calendarItems()->count());
        $this->assertSame('/resources/calendars/' . $copy->id, $response->json('visit.path'));
        $this->assertSame(
            "Calendario #{$copy->id} creato, ma si sovrappone a: {$conflict->name} (#{$conflict->id})",
            $response->json('danger')
        );
    }

    public function test_copy_of_a_calendar_without_items_warns_that_it_is_empty(): void
    {
        $empty = $this->createCalendar($this->company, $this->zone, $this->userType, ['name' => 'Calendario vuoto']);
        // Con date sovrapposte a quelle della copia: una copia vuota non somma ritiri, quindi niente
        // avviso di sovrapposizione.
        $this->createCalendarWithItems($this->company, $this->targetZone, $this->userType, [
            'start_date' => self::SEASON_STOP,
            'stop_date' => '2026-09-30',
        ]);

        $response = $this->runAction($empty, ['zone_id' => $this->targetZone->id, 'name' => 'Copia del vuoto'])
            ->assertOk();

        $copy = Calendar::where('name', 'Copia del vuoto')->sole();
        $this->assertSame('/resources/calendars/' . $copy->id, $response->json('visit.path'));
        $this->assertSame(
            "Calendario #{$copy->id} creato, ma l'originale non ha voci del calendario: la copia è vuota.",
            $response->json('danger')
        );
    }

    /**
     * @dataProvider sameValuesAsTheOriginal
     */
    public function test_copy_identical_to_the_original_is_blocked(array $overrides): void
    {
        $this->assertNoCalendarCreated(function () use ($overrides) {
            $response = $this->runAction($this->source, $overrides)->assertOk();

            $this->assertSame($this->identicalMessage($this->source), $response->json('danger'));
        });
    }

    public static function sameValuesAsTheOriginal(): array
    {
        return [
            'nothing changed' => [[]],
            'only a new name' => [['name' => 'Copia solo rinominata']],
        ];
    }

    public function test_copy_identical_to_another_calendar_with_items_is_blocked(): void
    {
        $twin = $this->createCalendarWithItems($this->company, $this->targetZone, $this->userType, ['name' => 'Copia già fatta']);

        $this->assertNoCalendarCreated(function () use ($twin) {
            $response = $this->runAction($this->source, ['zone_id' => $this->targetZone->id, 'name' => 'Copia ripetuta'])
                ->assertOk();

            $this->assertSame($this->identicalMessage($twin), $response->json('danger'));
        });
    }

    public function test_copy_with_only_new_dates_is_allowed(): void
    {
        $response = $this->runAction($this->source, [
            'name' => 'Stagione successiva',
            'start_date' => '2026-08-31',
            'stop_date' => '2027-06-27',
        ])->assertOk();

        $copy = Calendar::where('name', 'Stagione successiva')->sole();
        $this->assertSame('/resources/calendars/' . $copy->id, $response->json('visit.path'));
    }

    public function test_copy_with_only_a_new_user_type_is_allowed(): void
    {
        $domestic = UserType::factory()->create(['company_id' => $this->company->id]);

        $response = $this->runAction($this->source, ['name' => 'Altro tipo di utenza', 'user_type_id' => $domestic->id])
            ->assertOk();

        $copy = Calendar::where('name', 'Altro tipo di utenza')->sole();
        $this->assertSame('/resources/calendars/' . $copy->id, $response->json('visit.path'));
    }

    public function test_action_is_offered_on_the_index_toolbar_only_for_a_single_selected_calendar(): void
    {
        $second = $this->createCalendarWithItems($this->company, $this->targetZone, $this->userType);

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
        $this->createCalendarWithItems($this->company, $this->targetZone, $this->userType);
        $this->createCalendarWithItems($this->company, $this->targetZone, $this->userType, [
            'start_date' => '2026-09-01',
            'stop_date' => '2026-09-30',
        ]);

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
        $this->assertNoCalendarCreated(function () {
            $response = $this->runAction($this->otherCalendar, ['zone_id' => $this->targetZone->id, 'name' => 'Copia di altri'])
                ->assertOk();

            $this->assertSame(__('Sorry! You are not authorized to perform this action.'), $response->json('danger'));
            $this->assertNull($response->json('visit'));
        });
    }

    public function test_action_is_not_offered_on_another_company_calendar(): void
    {
        $this->assertNull($this->findAction($this->detailActions($this->otherCalendar)));
    }

    public function test_every_field_is_required(): void
    {
        $this->assertNoCalendarCreated(function () {
            $this->runAction($this->source, [
                'name' => '',
                'zone_id' => '',
                'user_type_id' => '',
                'start_date' => '',
                'stop_date' => '',
            ])->assertStatus(422)->assertJsonValidationErrors(['name', 'zone_id', 'user_type_id', 'start_date', 'stop_date']);
        });
    }

    public function test_stop_date_before_start_date_is_rejected(): void
    {
        $this->assertNoCalendarCreated(function () {
            $this->runAction($this->source, [
                'zone_id' => $this->targetZone->id,
                'start_date' => self::SEASON_STOP,
                'stop_date' => self::SEASON_START,
            ])->assertStatus(422)->assertJsonValidationErrors(['stop_date']);
        });
    }

    public function test_zone_and_user_type_of_another_company_are_rejected(): void
    {
        $this->assertNoCalendarCreated(function () {
            $this->runAction($this->source, [
                'zone_id' => $this->otherZone->id,
                'user_type_id' => $this->otherUserType->id,
            ])->assertStatus(422)->assertJsonValidationErrors(['zone_id', 'user_type_id']);
        });
    }

    public function test_action_name_and_field_labels_are_italian(): void
    {
        $action = $this->findAction($this->detailActions($this->source));

        $this->assertSame('Duplica calendario', $action['name']);
        $this->assertSame(
            ['Nome', 'Zona', 'Tipo di utenza', 'Data inizio', 'Data fine'],
            collect($action['fields'])->pluck('name')->all()
        );
    }

    private function runAction(Calendar $calendar, array $overrides)
    {
        $this->actingAs($this->admin);
        // Come in una richiesta Nova: Calendar si avvia con l'utente autenticato e registra l'hook
        // creating di booted(), che nei test non c'è se il model si è avviato prima di actingAs.
        Model::clearBootedModels();

        return $this->postJson(self::ACTION_URI, array_merge([
            'resources' => (string) $calendar->id,
            'name' => $this->source->name,
            'zone_id' => $this->source->zone_id,
            'user_type_id' => $this->source->user_type_id,
            'start_date' => $this->source->start_date->toDateString(),
            'stop_date' => $this->source->stop_date->toDateString(),
        ], $overrides));
    }

    private function detailActions(Calendar $calendar): array
    {
        return $this->actingAs($this->admin)
            ->getJson("/nova-api/calendars/actions?resourceId={$calendar->id}&display=detail")
            ->assertOk()
            ->json('actions');
    }

    private function findAction(array $actions): ?array
    {
        return collect($actions)->firstWhere('uriKey', self::URI_KEY);
    }

    private function assertNoCalendarCreated(callable $run): void
    {
        $calendarsBefore = Calendar::count();

        $run();

        $this->assertSame($calendarsBefore, Calendar::count());
    }

    private function identicalMessage(Calendar $calendar): string
    {
        return "Esiste già un calendario con la stessa zona, lo stesso tipo di utenza e le stesse date: {$calendar->name} (#{$calendar->id}). Cambia almeno uno di questi valori.";
    }

    private function createCalendarWithItems($company, $zone, $userType, array $attributes = [], int $items = 1): Calendar
    {
        $calendar = $this->createCalendar($company, $zone, $userType, $attributes);

        foreach ($this->createCalendarItems($calendar, $items) as $item) {
            $item->trashTypes()->attach(TrashType::factory()->create(['company_id' => $company->id])->id);
        }

        return $calendar;
    }
}
