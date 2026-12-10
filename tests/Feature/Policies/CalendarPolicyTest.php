<?php

namespace Tests\Feature\Policies;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\UserType;
use App\Nova\Calendar as CalendarResource;
use App\Nova\CalendarItem as CalendarItemResource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Http\Requests\NovaRequest;
use Spatie\Permission\Models\Role;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Il «Replicare» di Nova copia solo la riga di calendars: sui calendari lo sostituisce
 * «Duplica calendario» (oc:9119).
 */
class CalendarPolicyTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $admin;
    private Calendar $calendar;
    private CalendarItem $item;
    private NovaRequest $novaRequest;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('company_admin', 'web');

        $company = $this->createCompany();
        $zone = $this->createZone($company);
        $this->calendar = Calendar::factory()->create([
            'zone_id' => $zone->id,
            'user_type_id' => UserType::factory()->create(['company_id' => $company->id])->id,
            'company_id' => $company->id,
            'start_date' => '2026-06-29',
            'stop_date' => '2026-08-30',
        ]);
        $this->item = CalendarItem::factory()->create([
            'calendar_id' => $this->calendar->id,
            'day_of_week' => 1,
            'frequency' => 'weekly',
            'start_time' => '08:00',
            'stop_time' => '12:00',
        ]);

        $this->admin = $this->createUser($zone, $company, ['admin_company_id' => $company->id]);
        $this->admin->assignRole('company_admin');

        $this->novaRequest = NovaRequest::create('/nova-api/calendars');
        $this->novaRequest->setUserResolver(fn () => $this->admin);
    }

    public function test_calendar_cannot_be_replicated(): void
    {
        $this->assertFalse($this->admin->can('replicate', $this->calendar));
        $this->assertFalse((new CalendarResource($this->calendar))->authorizedToReplicate($this->novaRequest));
    }

    public function test_calendar_item_can_still_be_replicated(): void
    {
        $this->assertTrue((new CalendarItemResource($this->item))->authorizedToReplicate($this->novaRequest));
    }
}
