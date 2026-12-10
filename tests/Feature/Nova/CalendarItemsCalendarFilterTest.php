<?php

namespace Tests\Feature\Nova;

use App\Models\Calendar;
use App\Models\UserType;
use App\Nova\Filters\CalendarItemsCalendarFilter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Http\Requests\NovaRequest;
use Spatie\Permission\Models\Role;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Il filtro per calendario della index dei CalendarItem deve distinguere i calendari con lo
 * stesso nome: ERSU ne ha 18 nomi ripetuti, e ogni copia nasce con il nome dell'originale (oc:9119).
 */
class CalendarItemsCalendarFilterTest extends TestCase
{
    use DatabaseTransactions, FeatureTestV2UtilsFunctions;

    private const NAME = 'Marina di Pietrasanta (UD) Pietrasanta - Alta Stagione (Luglio, Agosto)';

    public function test_calendars_with_the_same_name_have_distinct_options(): void
    {
        Role::findOrCreate('company_admin', 'web');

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

        $admin = $this->createUser($marina, $company, ['admin_company_id' => $company->id]);
        $admin->assignRole('company_admin');
        $this->actingAs($admin);

        $options = (new CalendarItemsCalendarFilter())->options(NovaRequest::create('/nova-api/calendar-items'));

        $this->assertSame([
            self::NAME . " — {$marina->label} (#{$original->id})" => $original->id,
            self::NAME . " — {$balneare->label} (#{$copy->id})" => $copy->id,
        ], $options);
        $this->assertNotContains($foreign->id, $options);
    }

    private function createCalendar($company, $zone, $userType): Calendar
    {
        return Calendar::factory()->create([
            'name' => self::NAME,
            'zone_id' => $zone->id,
            'user_type_id' => $userType->id,
            'company_id' => $company->id,
            'start_date' => '2026-06-29',
            'stop_date' => '2026-08-30',
        ]);
    }
}
