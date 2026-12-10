<?php

namespace Tests\Feature\Nova;

use App\Models\UserType;
use App\Nova\Filters\CalendarItemsCalendarFilter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Il filtro per calendario della index dei CalendarItem deve distinguere i calendari con lo
 * stesso nome: ogni copia nasce con il nome dell'originale (oc:9119).
 */
class CalendarItemsCalendarFilterTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    public function test_calendars_with_the_same_name_have_distinct_options(): void
    {
        $company = $this->createCompany();
        $userType = UserType::factory()->create(['company_id' => $company->id]);
        $marina = $this->createZone($company);
        $balneare = $this->createZone($company);
        $original = $this->createCalendar($company, $marina, $userType);
        $copy = $this->createCalendar($company, $balneare, $userType);

        $otherCompany = $this->createCompany();
        $foreign = $this->createCalendar(
            $otherCompany,
            $this->createZone($otherCompany),
            UserType::factory()->create(['company_id' => $otherCompany->id])
        );

        $admin = $this->createCompanyAdmin($marina, $company);
        $request = NovaRequest::create('/nova-api/calendar-items');
        $request->setUserResolver(fn () => $admin);

        $options = (new CalendarItemsCalendarFilter())->options($request);

        $this->assertSame([
            self::SEASON_NAME . " — {$marina->label} (#{$original->id})" => $original->id,
            self::SEASON_NAME . " — {$balneare->label} (#{$copy->id})" => $copy->id,
        ], $options);
        $this->assertNotContains($foreign->id, $options);
    }
}
