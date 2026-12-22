<?php

namespace App\Nova\Filters;

use App\Models\TrashType;
use Laravel\Nova\Filters\Filter;
use Laravel\Nova\Http\Requests\NovaRequest;

/**
 * Filtro per TrashType della index dei CalendarItem, anche nella HasMany di Calendar (oc:9136).
 */
class CalendarItemsTrashTypeFilter extends Filter
{
    /**
     * Valore dell'opzione «Nessun tipo di rifiuto»: non vuoto, perché Nova scarta i filtri con valore ''.
     */
    public const NONE = 'none';

    /**
     * The filter's component.
     *
     * @var string
     */
    public $component = 'select-filter';

    public function name()
    {
        return __('by trash type');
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
        if ($value === self::NONE) {
            return $query->doesntHave('trashTypes');
        }

        // Il valore arriva dall'URL: un valore non numerico lascerebbe a Postgres un cast fallito.
        if (! ctype_digit((string) $value)) {
            return $query;
        }

        return $query->whereHas('trashTypes', fn ($trashTypes) => $trashTypes->whereKey((int) $value));
    }

    /**
     * Get the filter's available options.
     *
     * Nova indicizza le opzioni per etichetta: due TrashType con lo stesso nome finirebbero in
     * un'unica voce (stesso difetto corretto in oc:9119 per i calendari). L'id compare quindi
     * nell'etichetta solo per i nomi doppi; gli altri restano col solo nome, che il gestore conosce.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function options(NovaRequest $request)
    {
        $trashTypes = TrashType::query()
            ->where('company_id', $request->user()->admin_company_id)
            ->get()
            ->sortBy(fn (TrashType $trashType) => mb_strtolower((string) $trashType->name));

        $nameCounts = $trashTypes->countBy(fn (TrashType $trashType) => (string) $trashType->name);

        return $trashTypes
            ->mapWithKeys(function (TrashType $trashType) use ($nameCounts) {
                $name = (string) $trashType->name;
                $label = $nameCounts[$name] > 1 ? "{$name} (#{$trashType->id})" : $name;

                return [$label => $trashType->id];
            })
            ->put(__('No trash type'), self::NONE)
            ->toArray();
    }
}
