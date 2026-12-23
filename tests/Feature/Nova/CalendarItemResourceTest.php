<?php

namespace Tests\Feature\Nova;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\TrashType;
use App\Models\UserType;
use App\Nova\Filters\CalendarItemsCalendarFilter;
use App\Nova\Filters\CalendarItemsTrashTypeFilter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Colonna dei tipi di rifiuto nella Resource CalendarItem: pallino del colore e nome (oc:9136).
 */
class CalendarItemResourceTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $company;
    private $zone;
    private Calendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        $this->zone = $this->createZone($this->company);
        $userType = UserType::factory()->create(['company_id' => $this->company->id]);
        $this->calendar = $this->createCalendar($this->company, $this->zone, $userType);
    }

    public function test_each_trash_type_has_a_bordered_dot_with_its_color_and_its_name(): void
    {
        $item = $this->itemWith(['Vetro' => '#4a86e8', 'Carta' => '#754D17']);

        $html = $item->trashTypesBadgesHtml();

        $this->assertStringContainsString('background-color:#4a86e8;', $html);
        $this->assertStringContainsString('background-color:#754D17;', $html);
        $this->assertSame(2, substr_count($html, 'border:1px solid'));
        $this->assertStringContainsString('Vetro', $html);
        $this->assertStringContainsString('Carta', $html);
        $this->assertStringContainsString('flex-wrap:wrap', $html);
        // Il pallino non si restringe quando il nome va a capo (era un ovale, controllo a mano del 2026-12-22).
        $this->assertSame(2, substr_count($html, 'flex:0 0 10px'));
    }

    public function test_a_trash_type_without_a_valid_color_shows_only_its_name(): void
    {
        $item = $this->itemWith(['Vetro' => null, 'Carta' => 'red', 'Plastica' => '#fff']);

        $html = $item->trashTypesBadgesHtml();

        $this->assertStringNotContainsString('background-color', $html);
        $this->assertStringContainsString('Vetro', $html);
        $this->assertStringContainsString('Carta', $html);
        $this->assertStringContainsString('Plastica', $html);
    }

    public function test_the_trash_type_name_is_escaped(): void
    {
        $item = $this->itemWith(['Vetro <b>nuovo</b>' => '#4a86e8']);

        $html = $item->trashTypesBadgesHtml();

        $this->assertStringContainsString('Vetro &lt;b&gt;nuovo&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function test_an_item_without_trash_types_shows_a_dash(): void
    {
        $item = $this->createCalendarItems($this->calendar)->first();

        $this->assertSame('—', $item->trashTypesBadgesHtml());
    }

    public function test_the_index_shows_the_trash_types_column(): void
    {
        $item = $this->itemWith(['Vetro' => '#4a86e8']);

        $response = $this->actingAs($this->calendarManager())
            ->getJson('/nova-api/calendar-items')
            ->assertOk();

        $this->assertSame($item->trashTypesBadgesHtml(), $this->badgesFieldValue($response->json(), $item->id));
    }

    public function test_the_calendar_detail_has_many_shows_the_trash_types_column(): void
    {
        $item = $this->itemWith(['Vetro' => '#4a86e8']);

        $response = $this->actingAs($this->calendarManager())
            ->getJson('/nova-api/calendar-items?viaResource=calendars'
                . "&viaResourceId={$this->calendar->id}&viaRelationship=CalendarItems&relationshipType=hasMany")
            ->assertOk();

        $this->assertSame($item->trashTypesBadgesHtml(), $this->badgesFieldValue($response->json(), $item->id));
    }

    public function test_the_index_offers_the_trash_type_filter(): void
    {
        $response = $this->actingAs($this->calendarManager())
            ->getJson('/nova-api/calendar-items/filters')
            ->assertOk();

        $this->assertContains(CalendarItemsTrashTypeFilter::class, collect($response->json())->pluck('class')->all());
    }

    public function test_the_trash_type_filter_combines_with_the_calendar_filter_and_never_shows_other_companies(): void
    {
        $vetro = TrashType::factory()->create([
            'company_id' => $this->company->id,
            'name' => ['it' => 'Vetro', 'en' => 'Glass'],
        ]);
        $withVetro = $this->itemWith([]);
        $withVetro->trashTypes()->attach($vetro);
        $this->itemWith(['Carta' => '#1e619c']);

        $otherCalendar = $this->createCalendar(
            $this->company,
            $this->zone,
            UserType::factory()->create(['company_id' => $this->company->id])
        );
        $this->createCalendarItems($otherCalendar)->first()->trashTypes()->attach($vetro);

        // Item di un'altra company legato allo stesso TrashType: indexQuery deve escluderlo comunque.
        $otherCompany = $this->createCompany();
        $foreignCalendar = $this->createCalendar(
            $otherCompany,
            $this->createZone($otherCompany),
            UserType::factory()->create(['company_id' => $otherCompany->id])
        );
        $this->createCalendarItems($foreignCalendar)->first()->trashTypes()->attach($vetro);

        $filters = base64_encode(json_encode([
            [CalendarItemsCalendarFilter::class => $this->calendar->id],
            [CalendarItemsTrashTypeFilter::class => (string) $vetro->id],
        ]));

        $response = $this->actingAs($this->calendarManager())
            ->getJson('/nova-api/calendar-items?filters=' . urlencode($filters))
            ->assertOk();

        $this->assertSame([$withVetro->id], collect($response->json('resources'))->pluck('id.value')->all());
    }

    public function test_the_edit_form_shows_the_trash_types_as_html_and_the_create_form_does_not(): void
    {
        $item = $this->itemWith(['Vetro' => '#4a86e8']);
        $manager = $this->calendarManager();

        $update = $this->actingAs($manager)
            ->getJson("/nova-api/calendar-items/{$item->id}/update-fields?editing=true&editMode=update")
            ->assertOk();
        $heading = collect($update->json('fields'))->firstWhere('component', 'heading-field');

        $this->assertNotNull($heading, 'Heading dei tipi di rifiuto assente dal form di modifica');
        $this->assertTrue($heading['asHtml']);
        $this->assertStringContainsString(e(__('Trash Types')), $heading['value']);
        $this->assertStringContainsString($item->trashTypesBadgesHtml(), $heading['value']);

        $create = $this->actingAs($manager)
            ->getJson('/nova-api/calendar-items/creation-fields?editing=true&editMode=create')
            ->assertOk();

        $this->assertNull(collect($create->json('fields'))->firstWhere('component', 'heading-field'));
    }

    /**
     * @param  array<string, string|null>  $trashTypes  nome => colore
     */
    private function itemWith(array $trashTypes): CalendarItem
    {
        $item = $this->createCalendarItems($this->calendar)->first();

        foreach ($trashTypes as $name => $color) {
            $item->trashTypes()->attach(TrashType::factory()->create([
                'company_id' => $this->company->id,
                'name' => ['it' => $name, 'en' => $name],
                'color' => $color,
            ]));
        }

        return $item->fresh('trashTypes');
    }

    private function calendarManager()
    {
        $admin = $this->createCompanyAdmin($this->zone, $this->company);
        $admin->givePermissionTo(Permission::findOrCreate('manage_calendars', 'web'));

        return $admin;
    }

    private function badgesFieldValue(array $json, int $itemId): ?string
    {
        $row = collect($json['resources'])->firstWhere('id.value', $itemId);
        $this->assertNotNull($row, "CalendarItem {$itemId} non trovato nell'index");

        $field = collect($row['fields'])->firstWhere('attribute', 'trash_types_badges');
        $this->assertNotNull($field, 'Colonna dei tipi di rifiuto assente');
        // Senza wrapping la cella Nova ha whitespace-nowrap e i tipi non vanno a capo.
        $this->assertTrue($field['wrapping']);
        $this->assertTrue($field['asHtml']);

        return $field['value'];
    }
}
