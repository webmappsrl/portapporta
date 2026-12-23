<?php

namespace Tests\Feature\Nova;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\TrashType;
use App\Models\UserType;
use App\Nova\Filters\CalendarItemsTrashTypeFilter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Filtro per tipo di rifiuto della index dei CalendarItem (oc:9136).
 */
class CalendarItemsTrashTypeFilterTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $company;
    private $zone;
    private Calendar $calendar;
    private NovaRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $userType = UserType::factory()->create(['company_id' => $this->company->id]);
        $this->calendar = $this->createCalendar($this->company, $this->zone, $userType);

        $admin = $this->createCompanyAdmin($this->zone, $this->company);
        $this->request = NovaRequest::create('/nova-api/calendar-items');
        $this->request->setUserResolver(fn () => $admin);
    }

    public function test_options_are_the_company_trash_types_plus_no_trash_type(): void
    {
        $vetro = $this->trashType('Vetro');
        $carta = $this->trashType('Carta');
        $foreign = TrashType::factory()->create([
            'company_id' => $this->createCompany()->id,
            'name' => ['it' => 'Organico', 'en' => 'Organic'],
        ]);

        $options = (new CalendarItemsTrashTypeFilter())->options($this->request);

        $this->assertSame([
            'Carta' => $carta->id,
            'Vetro' => $vetro->id,
            __('No trash type') => CalendarItemsTrashTypeFilter::NONE,
        ], $options);
        $this->assertNotContains($foreign->id, $options);
    }

    public function test_trash_types_with_the_same_name_have_distinct_options(): void
    {
        $first = $this->trashType('Indifferenziato');
        $second = $this->trashType('Indifferenziato');

        $options = (new CalendarItemsTrashTypeFilter())->options($this->request);

        $this->assertSame($first->id, $options["Indifferenziato (#{$first->id})"]);
        $this->assertSame($second->id, $options["Indifferenziato (#{$second->id})"]);
    }

    public function test_a_trash_type_selects_the_items_that_have_it_also_with_other_types(): void
    {
        $vetro = $this->trashType('Vetro');
        $carta = $this->trashType('Carta');
        [$onlyVetro, $vetroAndCarta, $onlyCarta, $empty] = $this->createCalendarItems($this->calendar, 4);
        $onlyVetro->trashTypes()->attach($vetro);
        $vetroAndCarta->trashTypes()->attach([$vetro->id, $carta->id]);
        $onlyCarta->trashTypes()->attach($carta);

        $ids = $this->apply((string) $vetro->id);

        $this->assertEqualsCanonicalizing([$onlyVetro->id, $vetroAndCarta->id], $ids);
    }

    public function test_no_trash_type_selects_only_the_items_without_types(): void
    {
        [$withType, $empty] = $this->createCalendarItems($this->calendar, 2);
        $withType->trashTypes()->attach($this->trashType('Vetro'));

        $this->assertSame([$empty->id], $this->apply(CalendarItemsTrashTypeFilter::NONE));
    }

    public function test_a_non_numeric_value_leaves_the_query_unchanged(): void
    {
        $items = $this->createCalendarItems($this->calendar, 2);

        $this->assertEqualsCanonicalizing($items->pluck('id')->all(), $this->apply('abc'));
    }

    private function trashType(string $name): TrashType
    {
        return TrashType::factory()->create([
            'company_id' => $this->company->id,
            'name' => ['it' => $name, 'en' => $name],
        ]);
    }

    /**
     * @return array<int, int>
     */
    private function apply(string $value): array
    {
        $query = CalendarItem::query()->where('calendar_id', $this->calendar->id);

        return (new CalendarItemsTrashTypeFilter())
            ->apply($this->request, $query, $value)
            ->pluck('id')
            ->all();
    }
}
