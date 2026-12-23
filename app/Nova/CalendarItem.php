<?php

namespace App\Nova;

use App\Models\Company;
use Laravel\Nova\Fields\ID;
use Illuminate\Http\Request;
use Laravel\Nova\Fields\Date;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Heading;
use NovaAttachMany\AttachMany;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\FormData;
use Laravel\Nova\Fields\BelongsTo;
use Laravel\Nova\Fields\BelongsToMany;
use Laravel\Nova\Http\Requests\NovaRequest;
use App\Nova\Filters\CalendarItemsCalendarFilter;
use App\Nova\Filters\CalendarItemsTrashTypeFilter;
use Laravel\Nova\Query\Search\SearchableRelation;
use App\Nova\Actions\CalendarItemAdvancedReplicateAction;

class CalendarItem extends Resource
{
    public static function label()
    {
        return __('Calendar Items');
    }
    public static function createButtonLabel()
    {
        return __('Create Calendar Items');
    }

    /**
     * The model the resource corresponds to.
     *
     * @var string
     */
    public static $model = \App\Models\CalendarItem::class;

    public static $perPageViaRelationship = 20;

    /**
     * Eager load per la colonna dei TrashType sull'index, anche via HasMany di Calendar (oc:9136).
     * Sulla Resource e non sul model, per non cambiare la serializzazione dell'API V2.
     *
     * @var array
     */
    public static $with = ['trashTypes'];

    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public static $title = 'id';

    /**
     * Get the searchable columns for the resource.
     *
     * @return array
     */
    public static function searchableColumns()
    {
        return [new SearchableRelation('calendar', 'name'), new SearchableRelation('trashTypes', 'name')];
    }

    /**
     * Build an "index" query for the given resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function indexQuery(NovaRequest $request, $query)
    {
        $calendars = $request->user()->companyWhereAdmin->calendars->pluck('id')->toArray();
        return $query->whereIn('calendar_id', $calendars);
    }

    /**
     * Get the fields displayed by the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function fields(NovaRequest $request)
    {
        return [
            ID::make()->sortable(),
            BelongsTo::make(__('Calendar'), 'Calendar', Calendar::class),
            // Stessa resa su index, detail view e form (oc:9136). Nel form il Text di Nova ignora
            // asHtml (Form/TextField.vue usa un <input>): lì serve un Heading, fuori da fill e validazione.
            tap(
                Text::make(__('Trash Types'), 'trash_types_badges', fn () => $this->resource->trashTypesBadgesHtml())
                    ->asHtml()
                    ->exceptOnForms(),
                fn (Text $field) => $field->wrapping = true
            ),
            // Heading mostra il suo meta «value», non il valore risolto: l'HTML va passato lì.
            // In creazione l'item non ha ancora TrashType, quindi il Heading compare solo in modifica.
            Heading::make(__('Trash Types'))
                ->withMeta(['value' => '<p style="margin-bottom:8px;font-weight:600;">' . e(__('Trash Types')) . '</p>'
                    . $this->resource->trashTypesBadgesHtml()])
                ->asHtml()
                ->onlyOnForms()
                ->hideWhenCreating(),
            Select::make(__('Day of Week'), 'day_of_week')->options([
                0 => __('Sun'),
                1 => __('Mon'),
                2 => __('Tue'),
                3 => __('Wed'),
                4 => __('Thu'),
                5 => __('Fry'),
                6 => __('Sat'),
            ])->displayUsingLabels()
                ->required(),
            Select::make(__('Frequency'), 'frequency')->options([
                'weekly' => 'weekly',
                'biweekly' => 'biweekly',
            ])
                ->required(),
            Date::make(__('Base Date'), 'base_date')
                ->help('Only used for biweekly frequency. Supported format: YYYY-MM-DD')
                ->hideFromIndex(),
            Text::make(__('Start Hour'), 'start_time')
                ->help('Supported format: HH:MM:SS'),
            Text::make(__('Stop Hour'), 'stop_time')
                ->help('Supported format: HH:MM:SS'),

            BelongsToMany::make(__('Trash Types'), 'TrashTypes', TrashType::class),
        ];
    }

    /**
     * Get the cards available for the request.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function cards(NovaRequest $request)
    {
        return [];
    }

    /**
     * Get the filters available for the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function filters(NovaRequest $request)
    {
        return [
            new CalendarItemsCalendarFilter(),
            new CalendarItemsTrashTypeFilter(),
        ];
    }

    /**
     * Get the lenses available for the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function lenses(NovaRequest $request)
    {
        return [];
    }

    /**
     * Get the actions available for the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function actions(NovaRequest $request)
    {
        return [
            (new CalendarItemAdvancedReplicateAction($this->start_time, $this->stop_time))->onlyInline(),
        ];
    }
}
