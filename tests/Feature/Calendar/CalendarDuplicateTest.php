<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\TrashType;
use App\Models\UserType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Copia di un calendario con i suoi CalendarItem e i TrashType del pivot (oc:9119).
 */
class CalendarDuplicateTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private const COPIED_ATTRIBUTES = ['name', 'zone_id', 'user_type_id', 'start_date', 'stop_date', 'company_id'];

    private $company;
    private $zone;
    private $targetZone;
    private $userType;
    private Calendar $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $this->targetZone = $this->createZone($this->company);
        $this->userType = UserType::factory()->create(['company_id' => $this->company->id]);

        $this->source = $this->createCalendar($this->company, $this->zone, $this->userType);

        $weekly = CalendarItem::factory()->create([
            'calendar_id' => $this->source->id,
            'day_of_week' => 2,
        ]);
        $weekly->trashTypes()->attach(TrashType::factory()->count(2)->create(['company_id' => $this->company->id])->pluck('id'));

        $biweekly = CalendarItem::factory()->create([
            'calendar_id' => $this->source->id,
            'day_of_week' => 5,
            'frequency' => 'biweekly',
            'start_time' => '06:00',
            'stop_time' => '09:00',
            'base_date' => '2026-07-03',
        ]);
        $biweekly->trashTypes()->attach(TrashType::factory()->create(['company_id' => $this->company->id])->id);
    }

    public function test_duplicate_copies_every_calendar_item_with_its_trash_types(): void
    {
        $copy = $this->source->duplicate($this->attributesFor($this->targetZone, 'Copia balneare'));

        $this->assertSame('Copia balneare', $copy->name);
        $this->assertSame($this->targetZone->id, $copy->zone_id);
        $this->assertSame($this->userType->id, $copy->user_type_id);
        $this->assertSame(self::SEASON_START, $copy->start_date->toDateString());
        $this->assertSame(self::SEASON_STOP, $copy->stop_date->toDateString());
        $this->assertSame($this->company->id, $copy->company_id);

        $this->assertSame(
            $this->itemSignatures($this->source->fresh()),
            $this->itemSignatures($copy->fresh())
        );
        $this->assertEmpty(array_intersect(
            $this->source->calendarItems()->pluck('id')->all(),
            $copy->calendarItems()->pluck('id')->all()
        ));
    }

    public function test_duplicate_leaves_the_original_unchanged(): void
    {
        $before = $this->source->fresh()->only(self::COPIED_ATTRIBUTES);
        $itemIdsBefore = $this->source->calendarItems()->orderBy('id')->pluck('id')->all();
        $signaturesBefore = $this->itemSignatures($this->source->fresh());

        $this->source->duplicate($this->attributesFor($this->targetZone, 'Copia balneare'));

        $after = $this->source->fresh();
        $this->assertEquals($before, $after->only(self::COPIED_ATTRIBUTES));
        $this->assertSame($itemIdsBefore, $after->calendarItems()->orderBy('id')->pluck('id')->all());
        $this->assertSame($signaturesBefore, $this->itemSignatures($after));
    }

    public function test_duplicate_keeps_the_source_company_when_the_creating_hook_is_registered(): void
    {
        $otherCompany = $this->createCompany();
        $this->actingAs($this->createCompanyAdmin($this->createZone($otherCompany), $otherCompany));
        // Come in una richiesta Nova: il model si avvia con l'utente già autenticato e registra
        // l'hook creating di booted().
        Model::clearBootedModels();

        $copy = $this->source->duplicate($this->attributesFor($this->targetZone, 'Copia'));

        $this->assertSame($this->company->id, $copy->company_id);
    }

    public function test_duplicate_of_a_calendar_without_items_creates_an_empty_calendar(): void
    {
        $empty = $this->createCalendar($this->company, $this->zone, $this->userType);

        $copy = $empty->duplicate($this->attributesFor($this->targetZone, 'Copia vuota'));

        $this->assertTrue($copy->exists);
        $this->assertSame(0, $copy->calendarItems()->count());
    }

    public function test_duplicate_rolls_back_when_copying_an_item_fails(): void
    {
        $calendarsBefore = Calendar::count();
        $itemsBefore = CalendarItem::count();

        $created = 0;
        CalendarItem::created(function () use (&$created) {
            if (++$created === 2) {
                throw new RuntimeException('copy failed');
            }
        });

        try {
            $this->source->duplicate($this->attributesFor($this->targetZone, 'Copia interrotta'));
            $this->fail('RuntimeException expected');
        } catch (RuntimeException $e) {
            $this->assertSame('copy failed', $e->getMessage());
        }

        $this->assertSame($calendarsBefore, Calendar::count());
        $this->assertSame($itemsBefore, CalendarItem::count());
    }

    public function test_overlapping_calendars_returns_only_same_zone_and_user_type_with_items(): void
    {
        $target = $this->createCalendarWithItem($this->targetZone, '2026-06-01', '2026-06-30');

        $overlapping = $this->createCalendarWithItem($this->targetZone, '2026-06-15', '2026-07-15');
        $endingOnTheFirstDay = $this->createCalendarWithItem($this->targetZone, '2026-05-01', '2026-06-01');
        $startingOnTheLastDay = $this->createCalendarWithItem($this->targetZone, '2026-06-30', '2026-09-30');
        $this->createCalendar($this->company, $this->targetZone, $this->userType, ['start_date' => '2026-06-10', 'stop_date' => '2026-06-20']);
        $this->createCalendarWithItem($this->targetZone, '2026-05-01', '2026-05-31');
        $this->createCalendarWithItem($this->targetZone, '2026-07-01', '2026-07-31');
        $this->createCalendarWithItem($this->zone, '2026-06-01', '2026-06-30');
        $this->createCalendarWithItem($this->targetZone, '2026-06-01', '2026-06-30', UserType::factory()->create(['company_id' => $this->company->id]));

        $this->assertSame(
            [$overlapping->id, $endingOnTheFirstDay->id, $startingOnTheLastDay->id],
            $target->overlappingCalendars()->pluck('id')->all()
        );
    }

    public function test_calendar_without_items_overlaps_with_nothing(): void
    {
        $empty = $this->createCalendar($this->company, $this->zone, $this->userType);

        $this->assertTrue($empty->overlappingCalendars()->isEmpty());
    }

    public function test_same_zone_user_type_and_dates_finds_the_calendar_itself_and_the_others_with_items(): void
    {
        $twinWithItems = $this->createCalendarWithItem($this->zone, self::SEASON_START, self::SEASON_STOP);
        $this->createCalendar($this->company, $this->zone, $this->userType);
        $this->createCalendarWithItem($this->zone, self::SEASON_START, '2026-08-31');

        $this->assertSame(
            [$this->source->id, $twinWithItems->id],
            $this->source->calendarsWithSameZoneUserTypeAndDates($this->attributesFor($this->zone, 'Copia'))->pluck('id')->all()
        );
        $this->assertTrue(
            $this->source->calendarsWithSameZoneUserTypeAndDates($this->attributesFor($this->targetZone, 'Copia'))->isEmpty()
        );
    }

    private function createCalendarWithItem($zone, string $start, string $stop, $userType = null): Calendar
    {
        $calendar = $this->createCalendar($this->company, $zone, $userType ?? $this->userType, [
            'start_date' => $start,
            'stop_date' => $stop,
        ]);
        $this->createCalendarItems($calendar);

        return $calendar;
    }

    private function attributesFor($zone, string $name): array
    {
        return [
            'name' => $name,
            'zone_id' => $zone->id,
            'user_type_id' => $this->userType->id,
            'start_date' => self::SEASON_START,
            'stop_date' => self::SEASON_STOP,
        ];
    }

    /**
     * I CalendarItem di un calendario ridotti ai valori che la copia deve conservare.
     */
    private function itemSignatures(Calendar $calendar): array
    {
        return $calendar->calendarItems()->with('trashTypes')->get()
            ->map(fn (CalendarItem $item) => [
                'day_of_week' => (string) $item->day_of_week,
                'frequency' => $item->frequency,
                'start_time' => $item->start_time,
                'stop_time' => $item->stop_time,
                'base_date' => $item->base_date?->toDateString(),
                'trash_type_ids' => $item->trashTypes->pluck('id')->sort()->values()->all(),
            ])
            ->sortBy(fn (array $signature) => $signature['day_of_week'] . $signature['start_time'])
            ->values()
            ->all();
    }
}
