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
            static::creating(function ($calendar) {
                $calendar->company_id = auth()->user()->companyWhereAdmin->id;
            });
        }
    }

    public function calendarItems()
    {
        return $this->hasMany(CalendarItem::class);
    }

    /**
     * Crea un calendario nuovo con gli attributi dati e una copia di ogni CalendarItem, con i
     * TrashType del pivot. Tutto o niente: se una copia fallisce non resta nessun calendario (oc:9119).
     *
     * @param  array{name: string, zone_id: int, user_type_id: int, start_date: string, stop_date: string, company_id: int}  $attributes
     */
    public function duplicate(array $attributes): self
    {
        return DB::transaction(function () use ($attributes) {
            $copy = new self(Arr::only($attributes, ['name', 'zone_id', 'user_type_id', 'start_date', 'stop_date']));
            // Esplicito: l'hook di booted() si registra solo se c'è un utente autenticato quando il model si avvia.
            $copy->company_id = $attributes['company_id'];
            $copy->save();

            foreach ($this->calendarItems()->with('trashTypes')->get() as $item) {
                $itemCopy = $item->replicate();
                $itemCopy->calendar_id = $copy->id;
                $itemCopy->save();
                $itemCopy->trashTypes()->sync($item->trashTypes->pluck('id'));
            }

            return $copy;
        });
    }

    /**
     * Calendari della stessa company, zona e tipo di utenza, con almeno un CalendarItem e con date
     * che si intersecano con le sue (anche di un solo giorno): l'API ne somma le raccolte (oc:9119).
     */
    public function overlappingCalendars(): Collection
    {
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
