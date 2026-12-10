<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class Calendar extends Model
{
    use HasFactory;

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'stop_date' => 'date:Y-m-d',
    ];

    protected $fillable = [
        'name',
        'zone_id',
        'user_type_id',
        'start_date',
        'stop_date',
        'company_id',
    ];

    /**
     * The "booted" method of the model.
     *
     * @return void
     */
    protected static function booted()
    {
        if (auth()->check()) {
            // Solo se manca: il form di Nova non ha il campo company, una copia porta quella
            // dell'originale (oc:9119).
            static::creating(function ($calendar) {
                $calendar->company_id ??= auth()->user()->companyWhereAdmin->id;
            });
        }
    }

    public function calendarItems(): HasMany
    {
        return $this->hasMany(CalendarItem::class);
    }

    /**
     * Crea un calendario nuovo con gli attributi dati e una copia di ogni CalendarItem, con i
     * TrashType del pivot. Le altre colonne, company_id compreso, vengono dall'originale. Tutto o
     * niente: se una copia fallisce non resta nessun calendario (oc:9119).
     *
     * @param  array{name: string, zone_id: int, user_type_id: int, start_date: string, stop_date: string}  $attributes
     */
    public function duplicate(array $attributes): self
    {
        return DB::transaction(function () use ($attributes) {
            $copy = $this->withoutRelations()->replicate();
            $copy->fill(Arr::only($attributes, ['name', 'zone_id', 'user_type_id', 'start_date', 'stop_date']))->save();

            foreach ($this->calendarItems()->with('trashTypes')->get() as $item) {
                $item->replicateWithTrashTypes(['calendar_id' => $copy->id]);
            }

            return $copy;
        });
    }

    /**
     * Calendari della stessa company, zona e tipo di utenza, con almeno un CalendarItem e con date
     * che si intersecano con le sue (anche di un solo giorno): l'API ne somma le raccolte. Un
     * calendario senza CalendarItem non aggiunge raccolte, quindi non si sovrappone a nulla (oc:9119).
     *
     * L'API sceglie i calendari per zona e tipo di utenza (CalendarController › v1index,
     * V1IndexByZone): se cambia quella scelta, va riallineata anche questa.
     */
    public function overlappingCalendars(): Collection
    {
        if (! $this->calendarItems()->exists()) {
            return new Collection();
        }

        return self::query()
            ->where('company_id', $this->company_id)
            ->where('zone_id', $this->zone_id)
            ->where('user_type_id', $this->user_type_id)
            ->whereKeyNot($this->getKey())
            ->whereDate('start_date', '<=', $this->stop_date)
            ->whereDate('stop_date', '>=', $this->start_date)
            ->whereHas('calendarItems')
            ->orderBy('id')
            ->get();
    }

    /**
     * Calendari della company con la zona, il tipo di utenza e le date dati: questo calendario, se
     * coincide, e gli altri con almeno un CalendarItem, che l'API sommerebbe a una copia identica
     * (oc:9119).
     *
     * @param  array{zone_id: int, user_type_id: int, start_date: string, stop_date: string}  $attributes
     */
    public function calendarsWithSameZoneUserTypeAndDates(array $attributes): Collection
    {
        return self::query()
            ->where('company_id', $this->company_id)
            ->where('zone_id', $attributes['zone_id'])
            ->where('user_type_id', $attributes['user_type_id'])
            ->whereDate('start_date', $attributes['start_date'])
            ->whereDate('stop_date', $attributes['stop_date'])
            ->where(fn ($query) => $query->whereKey($this->getKey())->orWhereHas('calendarItems'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Nome con l'id, e con la zona se richiesta: distingue i calendari omonimi nei messaggi e nei
     * filtri di Nova (oc:9119).
     */
    public function displayLabel(bool $withZone = false): string
    {
        $zone = $withZone ? " — {$this->zone?->label}" : '';

        return "{$this->name}{$zone} (#{$this->id})";
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function userType()
    {
        return $this->belongsTo(UserType::class);
    }
}
