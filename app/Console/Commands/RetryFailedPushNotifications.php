<?php

namespace App\Console\Commands;

use App\Jobs\ProcessPushNotification;
use App\Models\PushNotification;
use Illuminate\Console\Command;

class RetryFailedPushNotifications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'push:retry-failed {--id=* : Specific notification IDs to retry} {--days=7 : Retry notifications from last N days}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Retry failed push notifications';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $ids = $this->option('id');
        $days = $this->option('days');

        if (!empty($ids)) {
            // Riprocessa notifiche specifiche - MA SOLO SE NON SONO GIÀ INVIATE
            $notifications = PushNotification::whereIn('id', $ids)
                ->where('status', false) // Solo quelle non inviate
                ->where('schedule_date', '<=', now()) // oc:9221: mai prima dell'orario programmato
                ->get();
            $this->info("Retrying specific notifications: " . implode(', ', $ids));
            
            // Avvisa se alcune notifiche sono già state inviate
            $alreadySent = PushNotification::whereIn('id', $ids)
                ->where('status', true)
                ->get();
            if ($alreadySent->isNotEmpty()) {
                $this->warn("Skipping already sent notifications: " . $alreadySent->pluck('id')->implode(', '));
            }
        } else {
            // Riprocessa notifiche fallite degli ultimi N giorni
            // CRITERI RIGOROSI: solo quelle mai processate o completamente fallite
            $notifications = PushNotification::where('status', false)
                ->where('created_at', '>=', now()->subDays($days))
                ->where(function($query) {
                    $query->whereNull('batch_status')
                          ->orWhereRaw("batch_status::text = '[]'")
                          ->orWhereJsonContains('batch_status', 'failed'); // Solo se tutti i batch sono falliti
                })
                ->where('schedule_date', '<=', now()) // oc:9221: mai prima dell'orario programmato
                ->get();
            $this->info("Retrying failed notifications from last {$days} days");
        }

        if ($notifications->isEmpty()) {
            $this->info('No failed notifications found to retry.');
            return 0;
        }

        $this->info("Found {$notifications->count()} notifications to retry.");

        foreach ($notifications as $notification) {
            $this->info("Retrying notification ID: {$notification->id} - {$notification->title}");
            
            try {
                // Esegui direttamente il job
                $job = new ProcessPushNotification($notification);
                $job->handle();
                $this->info("Processed notification {$notification->id} (the job skips it if it was already sent)");
            } catch (\Exception $e) {
                $this->error("❌ Failed to retry notification {$notification->id}: " . $e->getMessage());
            }
        }

        $this->info('Retry process completed.');
        return 0;
    }
}
