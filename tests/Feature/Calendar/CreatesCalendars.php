<?php

namespace Tests\Feature\Calendar;

use App\Models\Calendar;
use App\Models\CalendarItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * Calendari e CalendarItem per i test di «Duplica calendario» (oc:9119).
 */
trait CreatesCalendars
{
    protected const SEASON_NAME = 'Marina di Pietrasanta (UD) Pietrasanta - Alta Stagione (Luglio, Agosto)';
    protected const SEASON_START = '2026-06-29';
    protected const SEASON_STOP = '2026-08-30';

    protected function createCalendar($company, $zone, $userType, array $attributes = []): Calendar
    {
        return Calendar::factory()->create(array_merge([
            'name' => self::SEASON_NAME,
            'company_id' => $company->id,
            'zone_id' => $zone->id,
            'user_type_id' => $userType->id,
            'start_date' => self::SEASON_START,
            'stop_date' => self::SEASON_STOP,
        ], $attributes));
    }

    /**
     * CalendarItem su giorni consecutivi a partire dal lunedì, con i valori della factory.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\CalendarItem>
     */
    protected function createCalendarItems(Calendar $calendar, int $count = 1): Collection
    {
        return CalendarItem::factory()
            ->count($count)
            ->sequence(fn ($sequence) => ['day_of_week' => $sequence->index + 1])
            ->create(['calendar_id' => $calendar->id]);
    }
}
