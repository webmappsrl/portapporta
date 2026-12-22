<?php

namespace App\Console\Commands;

use App\Jobs\ProcessPushNotification;
use App\Models\PushNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class MonitorPushNotifications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'push:monitor {--dry-run : Only show what would be processed without actually processing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Monitor and process overdue push notifications';

    /** Minuti dopo l'orario programmato oltre i quali una notifica non si recupera più. */
    private const WINDOW_MINUTES = 60;

    /** Minuti lasciati al job ritardato prima che push:monitor intervenga. */
    private const GRACE_MINUTES = 10;

    /**
     * Notifiche non ancora inviate: status false o nullo, batch_status nullo o vuoto
     * (mai processate o fallite prima di creare i batch).
     */
    private function notSent()
    {
        return PushNotification::where(function ($query) {
            $query->where('status', false)->orWhereNull('status');
        })->where(function ($query) {
            $query->whereNull('batch_status')
                ->orWhereRaw("batch_status::text = '[]'"); // PostgreSQL syntax for JSON comparison
        });
    }

    /**
     * Una riga error, una volta sola, per ogni notifica appena uscita dalla finestra
     * senza essere partita: il comando gira ogni minuto, quindi la fascia è di un minuto.
     */
    private function logExpired($now): void
    {
        $expired = $this->notSent()
            ->where('schedule_date', '>', $now->copy()->subMinutes(self::WINDOW_MINUTES + 1))
            ->where('schedule_date', '<=', $now->copy()->subMinutes(self::WINDOW_MINUTES))
            ->get();

        foreach ($expired as $notification) {
            Log::error("Push notification {$notification->id} ({$notification->title}) scheduled at {$notification->schedule_date} was not sent within " . self::WINDOW_MINUTES . " minutes and will not be recovered.");
        }
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $dryRun = $this->option('dry-run');
        
        // oc:9221: recupera solo le notifiche programmate fra 60 e 10 minuti fa.
        // Il margine lascia lavorare il job ritardato; oltre i 60 minuti un avviso
        // non si invia più, perché arriverebbe troppo lontano dall'orario scelto.
        $now = now();
        if (! $dryRun) {
            $this->logExpired($now);
        }

        $overdueNotifications = $this->notSent()
            ->where('schedule_date', '>', $now->copy()->subMinutes(self::WINDOW_MINUTES))
            ->where('schedule_date', '<=', $now->copy()->subMinutes(self::GRACE_MINUTES))
            ->get();

        if ($overdueNotifications->isEmpty()) {
            $this->info('No overdue notifications found.');
            return 0;
        }

        $this->info("Found {$overdueNotifications->count()} overdue notifications.");
        
        if ($dryRun) {
            $this->warn("DRY RUN MODE - No notifications will be actually processed");
        } else {
            Log::channel('push_notifications')->warning("Found {$overdueNotifications->count()} overdue notifications that need processing");
        }

        foreach ($overdueNotifications as $notification) {
            $this->info(($dryRun ? "Would process" : "Processing") . " notification ID: {$notification->id} - {$notification->title} (scheduled: {$notification->schedule_date})");
            
            if (!$dryRun) {
                Log::channel('push_notifications')->info("Processing overdue notification ID: {$notification->id} - {$notification->title}");
                
                try {
                    // Esegui direttamente il job
                    $job = new ProcessPushNotification($notification);
                    $job->handle();
                    $this->info("Processed notification {$notification->id} (the job skips it if it was already sent)");
                    Log::channel('push_notifications')->info("Processed overdue notification {$notification->id}");
                } catch (\Exception $e) {
                    $this->error("❌ Failed to process notification {$notification->id}: " . $e->getMessage());
                    Log::channel('push_notifications')->error("Failed to process overdue notification {$notification->id}: " . $e->getMessage());
                }
            }
        }

        if ($dryRun) {
            $this->info('Dry run completed - no notifications were actually processed.');
        } else {
            $this->info('Monitoring process completed.');
        }
        return 0;
    }
}
