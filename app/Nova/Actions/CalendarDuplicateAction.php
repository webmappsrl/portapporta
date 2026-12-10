<?php

namespace App\Nova\Actions;

use App\Models\Calendar;
use App\Models\UserType;
use App\Models\Zone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Laravel\Nova\Actions\Action;
use Laravel\Nova\Fields\ActionFields;
use Laravel\Nova\Fields\Date;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;

/**
 * Copia un calendario con tutti i suoi CalendarItem e i TrashType, cambiando nome, zona, tipo di
 * utenza e date (oc:9119). Si lancia su un calendario per volta, dalla detail view o dalla riga
 * dell'index.
 *
 * Chi può lanciarla lo decide la Resource Calendar con canRun sulla policy update: solo sui
 * calendari della company dell'utente.
 */
class CalendarDuplicateAction extends Action
{
    public function __construct(private ?Calendar $source = null)
    {
    }

    public function name()
    {
        return __('Duplicate calendar');
    }

    public function uriKey()
    {
        return 'calendar-duplicate-action';
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\Calendar>  $models
     */
    public function handle(ActionFields $fields, Collection $models)
    {
        $source = $models->first();

        $attributes = [
            'name' => $fields->name,
            'zone_id' => (int) $fields->zone_id,
            'user_type_id' => (int) $fields->user_type_id,
            'start_date' => Carbon::parse($fields->start_date)->toDateString(),
            'stop_date' => Carbon::parse($fields->stop_date)->toDateString(),
        ];

        if ($this->isIdenticalTo($source, $attributes)) {
            return Action::danger(__('The copy has the same zone, user type and dates as the original: change at least one of them.'));
        }

        $copy = $source->duplicate($attributes + ['company_id' => $source->company_id]);

        $response = Action::visit('/resources/calendars/' . $copy->id);

        // Anche con sovrapposizioni si va sulla copia, con l'avviso: restando sull'originale chi non
        // legge il messaggio rilancia l'Action e crea un altro duplicato (oc:9119).
        $overlapping = $copy->overlappingCalendars();
        if ($overlapping->isNotEmpty()) {
            $response->withDangerMessage(__('Calendar #:id created, but it overlaps with: :calendars', [
                'id' => $copy->id,
                'calendars' => $overlapping->map(fn (Calendar $calendar) => "{$calendar->name} (#{$calendar->id})")->implode(', '),
            ]));
        }

        return $response;
    }

    public function fields(NovaRequest $request)
    {
        $zoneOptions = $this->companyOptions($request, 'zone', fn (int $companyId) => Zone::where('company_id', $companyId)->orderBy('label'));
        $userTypeOptions = $this->companyOptions($request, 'user-type', fn (int $companyId) => UserType::where('company_id', $companyId)->orderBy('id'));

        return [
            Text::make(__('Name'), 'name')
                ->rules('required', 'max:255')
                ->default($this->source?->name),
            Select::make(__('zone'), 'zone_id')
                ->options($zoneOptions)
                ->rules('required', Rule::in($zoneOptions->keys()->all()))
                ->default($this->source?->zone_id),
            Select::make(__('userType'), 'user_type_id')
                ->options($userTypeOptions)
                ->rules('required', Rule::in($userTypeOptions->keys()->all()))
                ->default($this->source?->user_type_id),
            Date::make(__('Start Date'), 'start_date')
                ->rules('required', 'date')
                ->default($this->source?->start_date?->toDateString()),
            Date::make(__('Stop Date'), 'stop_date')
                ->rules('required', 'date', 'after_or_equal:start_date')
                ->default($this->source?->stop_date?->toDateString()),
        ];
    }

    private function isIdenticalTo(Calendar $source, array $attributes): bool
    {
        return $source->zone_id === $attributes['zone_id']
            && $source->user_type_id === $attributes['user_type_id']
            && $source->start_date->toDateString() === $attributes['start_date']
            && $source->stop_date->toDateString() === $attributes['stop_date'];
    }

    /**
     * Opzioni label → id della company dell'utente, calcolate una volta per richiesta: sulla index
     * i campi dell'Action si serializzano per ogni riga.
     *
     * @param  callable(int): \Illuminate\Database\Eloquent\Builder  $query
     */
    private function companyOptions(NovaRequest $request, string $key, callable $query): Collection
    {
        $cacheKey = 'calendar-duplicate-action.' . $key;

        if (! $request->attributes->has($cacheKey)) {
            $companyId = (int) $request->user()?->admin_company_id;
            $request->attributes->set($cacheKey, $query($companyId)->get()->pluck('label', 'id'));
        }

        return $request->attributes->get($cacheKey);
    }
}
