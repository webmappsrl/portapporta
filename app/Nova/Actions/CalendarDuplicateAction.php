<?php

namespace App\Nova\Actions;

use App\Models\Calendar;
use App\Models\UserType;
use App\Models\Zone;
use App\Nova\Calendar as CalendarResource;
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
 * dell'index, e solo su un calendario che l'utente può vedere, cioè della sua company.
 */
class CalendarDuplicateAction extends Action
{
    /**
     * @param  \App\Models\Calendar|null  $prefill  il calendario della riga o della detail view, da
     *     cui si precompilano i campi del modal; quello da copiare arriva a handle()
     */
    public function __construct(private ?Calendar $prefill = null)
    {
        $this->sole()
            ->canSee(fn ($request) => $request->user()?->can('create', Calendar::class) ?? false)
            // Con la policy view l'Action e i suoi valori precompilati non compaiono sui calendari
            // di altre company, e Nova la esegue solo sui calendari dell'utente.
            ->canRun(fn ($request, $calendar) => $request->user()?->can('view', $calendar)
                && $request->user()->can('create', Calendar::class));
    }

    public function name()
    {
        return __('Duplicate calendar');
    }

    /**
     * Chiave fissa: quella di default di Nova deriva dal nome, che è tradotto.
     */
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

        $identical = $source->calendarsWithSameZoneUserTypeAndDates($attributes);
        if ($identical->isNotEmpty()) {
            return Action::danger(__('A calendar with the same zone, user type and dates already exists: :calendars. Change at least one of them.', [
                'calendars' => $this->labels($identical),
            ]));
        }

        $copy = $source->duplicate($attributes);

        $response = Action::visit('/resources/' . CalendarResource::uriKey() . '/' . $copy->id);

        if (! $copy->calendarItems()->exists()) {
            return $response->withDangerMessage(__('Calendar #:id created, but the original has no calendar items: the copy is empty.', [
                'id' => $copy->id,
            ]));
        }

        // Anche con sovrapposizioni si va sulla copia, con l'avviso: restando sull'originale chi non
        // legge il messaggio rilancia l'Action e crea un altro duplicato (oc:9119).
        $overlapping = $copy->overlappingCalendars();
        if ($overlapping->isNotEmpty()) {
            $response->withDangerMessage(__('Calendar #:id created, but it overlaps with: :calendars', [
                'id' => $copy->id,
                'calendars' => $this->labels($overlapping),
            ]));
        }

        return $response;
    }

    public function fields(NovaRequest $request)
    {
        $zoneOptions = $this->optionsForUserCompany($request, 'zone', fn (int $companyId) => Zone::where('company_id', $companyId)->orderBy('label'));
        $userTypeOptions = $this->optionsForUserCompany($request, 'user-type', fn (int $companyId) => UserType::where('company_id', $companyId)->orderBy('id'));

        return [
            Text::make(__('Name'), 'name')
                ->rules('required', 'max:255')
                ->default($this->prefill?->name),
            Select::make(__('zone'), 'zone_id')
                ->options($zoneOptions)
                ->rules('required', Rule::in($zoneOptions->keys()->all()))
                ->default($this->prefill?->zone_id),
            Select::make(__('userType'), 'user_type_id')
                ->options($userTypeOptions)
                ->rules('required', Rule::in($userTypeOptions->keys()->all()))
                ->default($this->prefill?->user_type_id),
            Date::make(__('Start Date'), 'start_date')
                ->rules('required', 'date')
                ->default($this->prefill?->start_date?->toDateString()),
            Date::make(__('Stop Date'), 'stop_date')
                ->rules('required', 'date', 'after_or_equal:start_date')
                ->default($this->prefill?->stop_date?->toDateString()),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\Calendar>  $calendars
     */
    private function labels(Collection $calendars): string
    {
        return $calendars->map(fn (Calendar $calendar) => $calendar->displayLabel())->implode(', ');
    }

    /**
     * Opzioni id → label della company dell'utente, calcolate una volta per richiesta: sulla index
     * i campi dell'Action si serializzano per ogni riga.
     *
     * @param  callable(int): \Illuminate\Database\Eloquent\Builder  $query
     */
    private function optionsForUserCompany(NovaRequest $request, string $key, callable $query): Collection
    {
        $cacheKey = $this->uriKey() . '.' . $key;

        if (! $request->attributes->has($cacheKey)) {
            $companyId = (int) $request->user()?->admin_company_id;
            $request->attributes->set($cacheKey, $query($companyId)->get()->pluck('label', 'id'));
        }

        return $request->attributes->get($cacheKey);
    }
}
