<?php

namespace Tests\Feature\Nova;

use App\Models\UserType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Form standard della Resource Calendar: la regola sulle date è la stessa del modal di
 * «Duplica calendario», dove l'utente arriva subito dopo una copia (oc:9119).
 */
class CalendarResourceTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    public function test_stop_date_before_start_date_is_rejected_in_the_edit_form(): void
    {
        $company = $this->createCompany();
        $zone = $this->createZone($company);
        $userType = UserType::factory()->create(['company_id' => $company->id]);
        $calendar = $this->createCalendar($company, $zone, $userType);

        $this->actingAs($this->createCompanyAdmin($zone, $company))
            ->putJson("/nova-api/calendars/{$calendar->id}?editing=true&editMode=update", [
                'name' => $calendar->name,
                'zone' => $zone->id,
                'userType' => $userType->id,
                'start_date' => self::SEASON_STOP,
                'stop_date' => self::SEASON_START,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stop_date']);

        $this->assertSame(self::SEASON_STOP, $calendar->fresh()->stop_date->toDateString());
    }
}
