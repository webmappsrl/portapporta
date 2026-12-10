<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalendarItem extends Model
{

    protected $fillable = [
        'calendar_id',
        'start_date',
        'stop_date',
        'start_time',
        'stop_time',
        'trash_type_id',
        'company_id',
        'day_of_week',
        'frequency',
        'base_date',
    ];

    protected $casts = [
        'base_date' => 'date',
    ];
    use HasFactory;

    public function calendar()
    {
        return $this->belongsTo(Calendar::class);
    }

    public function trashTypes()
    {
        return $this->belongsToMany(TrashType::class);
    }

    /**
     * Copia del CalendarItem con gli attributi dati e gli stessi TrashType del pivot (oc:9119).
     */
    public function replicateWithTrashTypes(array $attributes): self
    {
        $copy = $this->replicate();
        $copy->fill($attributes)->save();
        $copy->trashTypes()->sync($this->trashTypes->pluck('id'));

        return $copy;
    }
}
