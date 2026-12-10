<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\TrashType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Copia di un calendario con i suoi CalendarItem e i TrashType del pivot (oc:9119).
 */
class CalendarDuplicateTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $company;
    private $zone;
    private $otherZone;
    private $userType;
    private Calendar $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $this->otherZone = $this->createZone($this->company);
        $this->userType = $this->createUserType();

        $this->source = $this->createCalendar($this->zone, '2026-06-29', '2026-08-30');

        $weekly = CalendarItem::factory()->create([
            'calendar_id' => $this->source->id,
            'day_of_week' => 2,
            'frequency' => 'weekly',
            'start_time' => '08:00',
            'stop_time' => '12:00',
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

    protected function tearDown(): void
    {
        CalendarItem::flushEventListeners();
        parent::tearDown();
    }

    public function test_duplicate_copies_every_calendar_item_with_its_trash_types(): void
    {
        $copy = $this->source->duplicate($this->attributesFor($this->otherZone, 'Copia balneare'));

        $this->assertSame('Copia balneare', $copy->name);
        $this->assertSame($this->otherZone->id, $copy->zone_id);
        $this->assertSame($this->userType->id, $copy->user_type_id);
        $this->assertSame('2026-06-29', $copy->start_date->toDateString());
        $this->assertSame('2026-08-30', $copy->stop_date->toDateString());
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
        $before = $this->source->fresh()->only(['name', 'zone_id', 'user_type_id', 'start_date', 'stop_date', 'company_id']);
        $itemIdsBefore = $this->source->calendarItems()->orderBy('id')->pluck('id')->all();
        $signaturesBefore = $this->itemSignatures($this->source->fresh());

        $this->source->duplicate($this->attributesFor($this->otherZone, 'Copia balneare'));

        $after = $this->source->fresh();
        $this->assertEquals($before, $after->only(['name', 'zone_id', 'user_type_id', 'start_date', 'stop_date', 'company_id']));
        $this->assertSame($itemIdsBefore, $after->calendarItems()->orderBy('id')->pluck('id')->all());
        $this->assertSame($signaturesBefore, $this->itemSignatures($after));
    }

    public function test_duplicate_of_a_calendar_without_items_creates_an_empty_calendar(): void
    {
        $empty = $this->createCalendar($this->zone, '2026-06-29', '2026-08-30');

        $copy = $empty->duplicate($this->attributesFor($this->otherZone, 'Copia vuota'));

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
            $this->source->duplicate($this->attributesFor($this->otherZone, 'Copia interrotta'));
            $this->fail('RuntimeException expected');
        } catch (RuntimeException $e) {
            $this->assertSame('copy failed', $e->getMessage());
        }

        $this->assertSame($calendarsBefore, Calendar::count());
        $this->assertSame($itemsBefore, CalendarItem::count());
    }

    public function test_overlapping_calendars_returns_only_same_zone_and_user_type_with_items(): void
    {
        $target = $this->createCalendar($this->otherZone, '2026-06-01', '2026-06-30');

        $overlapping = $this->createCalendarWithItem($this->otherZone, '2026-06-15', '2026-07-15');
        $sharingLastDay = $this->createCalendarWithItem($this->otherZone, '2026-06-30', '2026-09-30');
        $this->createCalendar($this->otherZone, '2026-06-10', '2026-06-20');
        $this->createCalendarWithItem($this->otherZone, '2026-05-01', '2026-05-31');
        $this->createCalendarWithItem($this->zone, '2026-06-01', '2026-06-30');
        $this->createCalendarWithItem($this->otherZone, '2026-06-01', '2026-06-30', $this->createUserType());

        $this->assertSame(
            [$overlapping->id, $sharingLastDay->id],
            $target->overlappingCalendars()->pluck('id')->all()
        );
    }

    private function createCalendar($zone, string $start, string $stop, $userType = null): Calendar
    {
        return Calendar::factory()->create([
            'zone_id' => $zone->id,
            'user_type_id' => ($userType ?? $this->userType)->id,
            'company_id' => $this->company->id,
            'start_date' => $start,
            'stop_date' => $stop,
        ]);
    }

    private function createCalendarWithItem($zone, string $start, string $stop, $userType = null): Calendar
    {
        $calendar = $this->createCalendar($zone, $start, $stop, $userType);
        CalendarItem::factory()->create([
            'calendar_id' => $calendar->id,
            'day_of_week' => 1,
            'frequency' => 'weekly',
            'start_time' => '07:00',
            'stop_time' => '10:00',
        ]);

        return $calendar;
    }

    private function attributesFor($zone, string $name): array
    {
        return [
            'name' => $name,
            'zone_id' => $zone->id,
            'user_type_id' => $this->userType->id,
            'start_date' => '2026-06-29',
            'stop_date' => '2026-08-30',
            'company_id' => $this->company->id,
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
