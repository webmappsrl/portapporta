<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PushNotification extends Model
{
    use HasFactory;
    protected $casts = [
        'schedule_date' => 'datetime', // Aggiungi questo per castare il campo come 'datetime'
        'zone_ids' => 'array',
        'batch_status' => 'array',
    ];
    protected $fillable = [
        'created_at',
        'batch_status'
    ];

    /**
     * Token FCM distinti degli utenti della company con almeno un indirizzo
     * in una delle zone della notifica (oc:9221).
     *
     * Una query sola: il numero di query non cresce con il numero di utenti.
     */
    public function recipientTokens(): array
    {
        $zoneIds = $this->zone_ids ?? [];
        if (empty($zoneIds)) {
            return [];
        }

        return User::query()
            ->whereNotNull('fcm_token')
            ->where('app_company_id', $this->company_id)
            ->whereExists(function ($query) use ($zoneIds) {
                $query->selectRaw('1')
                    ->from('addresses')
                    ->whereColumn('addresses.user_id', 'users.id')
                    ->whereIn('addresses.zone_id', $zoneIds);
            })
            ->distinct()
            ->pluck('fcm_token')
            ->values()
            ->all();
    }
}
