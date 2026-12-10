<?php

namespace Tests\Feature\Policies;

use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\UserType;
use App\Nova\Calendar as CalendarResource;
use App\Nova\CalendarItem as CalendarItemResource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Il «Replicare» di Nova copia solo la riga di calendars: sui calendari lo sostituisce
 * «Duplica calendario» (oc:9119).
 */
class CalendarPolicyTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private $admin;
    private Calendar $calendar;
    private CalendarItem $item;
    private NovaRequest $novaRequest;

    protected function setUp(): void
    {
        parent::setUp();

        $company = $this->createCompany();
        $zone = $this->createZone($company);
        $this->calendar = $this->createCalendar($company, $zone, UserType::factory()->create(['company_id' => $company->id]));
        $this->item = $this->createCalendarItems($this->calendar)->first();

        $this->admin = $this->createCompanyAdmin($zone, $company);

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
