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
     * HTML dei TrashType dell'item per Nova: pallino del colore e nome, in linea con a capo (oc:9136).
     *
     * Solo stili inline: le classi Tailwind scritte qui potrebbero mancare dal CSS compilato di Nova.
     * Il colore entra nello style solo se è #rrggbb; il nome passa sempre da e().
     */
    public function trashTypesBadgesHtml(): string
    {
        $trashTypes = $this->trashTypes;

        if ($trashTypes->isEmpty()) {
            return '—';
        }

        $badges = $trashTypes->map(function (TrashType $trashType) {
            $color = (string) $trashType->color;
            // flex:0 0 10px: senza, quando il nome va a capo il flex restringe il pallino e diventa un ovale.
            // Bordo grigio a metà opacità: si vede sia sullo sfondo chiaro sia su quello scuro di Nova.
            $dot = preg_match('/^#[0-9a-f]{6}$/i', $color)
                ? '<span style="flex:0 0 10px;width:10px;height:10px;margin-top:0.4em;border-radius:50%;'
                    . 'box-sizing:border-box;border:1px solid rgba(128,128,128,.5);background-color:' . $color . ';"></span>'
                : '';

            return '<span style="display:inline-flex;align-items:flex-start;gap:4px;">'
                . $dot . e((string) $trashType->name) . '</span>';
        })->implode('');

        return '<span style="display:flex;flex-wrap:wrap;gap:4px 12px;">' . $badges . '</span>';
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
