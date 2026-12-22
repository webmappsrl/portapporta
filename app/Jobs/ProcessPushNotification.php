<?php

namespace App\Jobs;

use Throwable;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\Models\PushNotification;

class ProcessPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $pushNotification;
    protected $maxRetries = 3;

    public function __construct(PushNotification $pushNotification)
    {
        $this->pushNotification = $pushNotification;
    }

    public function handle()
    {
        $logger = Log::channel('push_notifications');

        // oc:9221: lo stato si rilegge dal database, non dal model serializzato
        // o passato da push:monitor, che può essere vecchio.
        $this->pushNotification->refresh();
        if ($this->alreadyProcessed($logger)) {
            return;
        }

        // oc:9221: job ritardato e push:monitor non devono processare la stessa notifica insieme.
        $lock = Cache::lock("push-notification:{$this->pushNotification->id}", 600);
        if (! $lock->get()) {
            $logger->warning("Notification {$this->pushNotification->id} is being processed by another process. Skipping to prevent duplicates.");
            return;
        }

        try {
            $this->pushNotification->refresh();
            if ($this->alreadyProcessed($logger)) {
                return;
            }
            $this->process($logger);
        } finally {
            $lock->release();
        }
    }

    private function alreadyProcessed($logger): bool
    {
        // CONTROLLO ANTI-DUPLICAZIONE: Se la notifica è già stata processata, non fare nulla
        if ($this->pushNotification->status === true) {
            $logger->warning("Notification {$this->pushNotification->id} already sent successfully. Skipping to prevent duplicates.");
            return true;
        }

        // CONTROLLO ANTI-DUPLICAZIONE: Se ha già batch_status, significa che è già stata processata
        if (!is_null($this->pushNotification->batch_status) && !empty($this->pushNotification->batch_status)) {
            $logger->warning("Notification {$this->pushNotification->id} already has batch_status. Skipping to prevent duplicates.");
            return true;
        }

        return false;
    }

    private function process($logger): void
    {
        $zones = $this->pushNotification->zone_ids;

        $logger->info("Processing push notifications: {$this->pushNotification->title}");
        $logger->info("Company ID: {$this->pushNotification->company_id}, Message: {$this->pushNotification->message}");
        $logger->info("Zones: " . json_encode($zones));

        // oc:9221: una query sola invece di una per utente (45 s per ERSU con 17.861 utenti).
        $fcmTokens = $this->pushNotification->recipientTokens();
        $logger->info("Total tokens to send: " . count($fcmTokens));

        // Verifica se ci sono token da inviare
        if (empty($fcmTokens)) {
            $logger->warning("No FCM tokens found for zones: " . json_encode($zones));
            $this->pushNotification->batch_status = [];
            $this->pushNotification->status = true; // Considera completata anche se non ci sono destinatari
            $this->pushNotification->save();
            return;
        }

        $tokenBatches = array_chunk($fcmTokens, 999);
        $logger->info("Total batches to send: " . count($tokenBatches));

        $batchStatus = [];
        // $this->pushNotification->status = false; # this is handled into the observer

        //PREPARE BATCH
        $jobs = [];
        foreach ($tokenBatches as $index => $batch) {
            $jobs[] = new SendBatchNotification($this->pushNotification, $batch, $index);
            $batchStatus[$index] = 'failed'; //set failed as default batch status
        }
        $this->pushNotification->batch_status = $batchStatus;
        $this->pushNotification->save();

        //jobs are chained, we execute batches 1 per time to avoid problems with db writes on batch_status column
        try {
            $batch = Bus::batch([$jobs])->name("Push notification: {$this->pushNotification->id}")->dispatch();
            $logger->info("Batch created successfully with ID: " . $batch->id);
        } catch (\Exception $e) {
            $logger->error("Batch creation failed: " . $e->getMessage());
            
            // CONTROLLO ANTI-DUPLICAZIONE: Ricarica la notifica dal DB per vedere se nel frattempo è stata processata
            $freshNotification = PushNotification::find($this->pushNotification->id);
            if ($freshNotification->status === true) {
                $logger->warning("Notification {$this->pushNotification->id} was processed by another process. Skipping fallback to prevent duplicates.");
                return;
            }
            
            $logger->info("Falling back to direct job execution");
            
            // Fallback: esegui i job direttamente
            foreach ($jobs as $index => $job) {
                try {
                    $job->handle();
                    $logger->info("Direct job execution successful for batch " . ($index + 1));
                } catch (\Exception $jobError) {
                    $logger->error("Direct job execution failed for batch " . ($index + 1) . ": " . $jobError->getMessage());
                    // Il batch status rimane 'failed' come impostato di default
                }
            }
        }
    }
}
