<?php

namespace App\Nova\Filters;

use App\Models\Calendar;
use Laravel\Nova\Filters\Filter;
use Laravel\Nova\Http\Requests\NovaRequest;

class CalendarItemsCalendarFilter extends Filter
{
    /**
     * The filter's component.
     *
     * @var string
     */
    public $component = 'select-filter';


    public function name()
    {
        return __('by calendar');
    }


    /**
     * Apply the filter to the given query.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  mixed  $value
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function apply(NovaRequest $request, $query, $value)
    {
        return $query->where('calendar_id', $value);
    }

    /**
     * Get the filter's available options.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function options(NovaRequest $request)
    {
        // Chiave con zona e id: con il solo nome i calendari omonimi finivano in un'unica voce (oc:9119).
        return Calendar::with('zone')
            ->where('company_id', auth()->user()->companyWhereAdmin->id)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Calendar $calendar) => [
                "{$calendar->name} — {$calendar->zone?->label} (#{$calendar->id})" => $calendar->id,
            ])
            ->toArray();
    }
}
