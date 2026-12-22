> Ticket: oc:9221
> Overview approvata il 2026-12-22 · impronta `f65014c711ae045bc4682b6632a99c7f44cb1f3f`

# Notes — URGENTE: Problema notifiche app

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

### Task 5: simulazione sui dati di produzione

2026-12-22 — Decide: agente, mostrato al dev con la tabella. Il piano si aspettava «nuova ≥ vecchia», ma la logica vecchia conta **utenti** e quella nuova **token distinti**: per 19 notifiche su 30 la nuova dà meno destinatari (#323: 5.093 → 5.064). A parità di unità la nuova è sempre ≥ della vecchia (#323: 5.026 token distinti con la vecchia, 5.064 con la nuova; 5.131 utenti con la nuova). La differenza fra utenti e token sono dispositivi che con la logica vecchia ricevevano la stessa notifica due volte. Simulazione del 22/12 alle 10:50, sola lettura, logica vecchia calcolata con il primo indirizzo per `id`:

| Orario | Notifiche | Vecchia (utenti) | Nuova (token distinti) | Tempo massimo nuova |
|---|---|---|---|---|
| 22/12 18:00 | #311–317 | 50 – 589 | 48 – 582 | 0,027 s |
| 24/12 15:00 | #323, 324, 327, 331, 335, 339, 345 | 180 – 5.093 | 187 – 5.064 | 0,039 s |
| 28/12 18:00 | #310, 320, 321, 329, 332, 337, 340, 343 | 180 – 5.093 | 187 – 5.064 | 0,035 s |
| 31/12 15:00/18:00 | #322, 325, 328, 333, 336, 341, 344 | 180 – 5.093 | 187 – 5.064 | 0,036 s |
| 07/12/2027 | #303 | 1.418 | 1.403 | 0,030 s |

Le notifiche sono 30 e non 29 come nel piano: la simulazione include anche la #303, programmata per il 2027, che in redis è comunque un job ritardato.

### Task 3: il job non processa due volte la stessa notifica

2026-12-22 — Il test `test_dispatches_one_batch_per_999_tokens` si chiama `test_dispatches_one_batch_job_per_999_tokens` e conta i job con `$batch->jobs->flatten()->count()`: il job passa a `Bus::batch()` una **catena** (`[$jobs]`), quindi il batch ha un solo elemento che contiene i due `SendBatchNotification`. Il controllo dello stato e la logica del lock sono estratti in `alreadyProcessed()` e `process()` per poterli ripetere dentro il lock.

### Task 4: push:monitor con finestra di recupero, nello scheduler

2026-12-22 — In più rispetto al piano: `test_ignores_notification_already_sent`; la riga `error` delle notifiche scadute non si scrive con `--dry-run`; `withoutOverlapping(5)` invece di `withoutOverlapping()` (review, vedi Decisioni). Il test della riga `error` crea notifiche a 30, 60,5 e 62 minuti e verifica una sola chiamata, con l'id della scaduta.

## Bug trovati

- 2026-12-22 — `push:retry` (`StartPushNotificationFromBatch`) non fa più nulla da quando in produzione il job ha i controlli anti-duplicato (gennaio 2026): imposta `batch_status` e poi il job lo salta. Non corretto qui, vedi Follow-up.

- 2026-12-22 — `ProcessPushNotification` interrotto per timeout il 21/12 alle 18:00: 7 notifiche ERSU su 8 non partite (`MaxAttemptsExceededException`). Causa: 17.861 query su `addresses` senza indice su `user_id`, 45,46 s per notifica a server scarico (vedi [timing-report.md](timing-report.md)).
- 2026-12-22 — In produzione `ProcessPushNotification.php` era modificato e non committato, e `push:monitor` / `push:retry-failed` esistevano solo sul server.

## Decisioni

- 2026-12-22 — Deploy in produzione alle 11:08 (`6a46213`); il controllo dell'invio delle 18:00 lo fa il dev. L'aggiornamento della documentazione dopo il deploy va con un push diretto su `develop` (dev). **Scartato:** controllo automatico delle 18:00 da questa sessione.
- 2026-12-22 — Overview chiusa prima del deploy, con la `Verifica` di [R7](overview.md#r7) da completare: PR e merge su `main` subito, perché il server fa il deploy da `main`, ed esito del deploy e misure «dopo» in un push successivo (dev). **Scartato:** deploy dal branch con un solo merge dopo la prova delle 18:00.
- 2026-12-22 — Correzioni dalla review prima del commit (dev, «best practice»): `withoutOverlapping(5)` perché il mutex di default dura 24 ore nella cache `file` e un `schedule:run` interrotto spegnerebbe il recupero per un giorno; `push:retry-failed` filtra `schedule_date <= now()` perché senza filtro avrebbe inviato subito le 29 notifiche future create negli ultimi 7 giorni; messaggi di esito dei due comandi neutri, perché il job può saltare la notifica. **Scartato:** lasciare i comandi identici a produzione.
- 2026-12-22 — Il log `push_notifications.log` non scrive più i nomi degli utenti per zona: la query unica non li carica. Resta `Total tokens to send`.
- 2026-12-22 — Stack locale avviato con porte alternative (`DOCKER_PHP_PORT=9010`, mailpit 1026/8026, firebase 4010) per non fermare i container di forestas; il container si chiama `php_portapporta`.
- 2026-12-22 — Tag Orchestrator non associati: il dev ha scelto di saltare la proposta dei tag.
- 2026-12-22 — Le notifiche fallite il 21/12 non si rimandano: decide il cliente (dev).
- 2026-12-22 — Destinatari: basta **almeno un** indirizzo in zona (dev). **Scartato:** solo il primo indirizzo, perché il `first()` senza ordine di oggi non era una scelta di nessuno.
- 2026-12-22 — Finestra di `push:monitor` fra 60 e 10 minuti (dev). **Scartato:** 6 o 24 ore, perché un avviso sul ritiro rifiuti arrivato a notte fonda confonde più di quanto aiuti.
- 2026-12-22 — Horizon in produzione si riavvia con `docker restart horizon-prod-pap`: `horizon:terminate` lanciato da `php-prod-pap` manderebbe `SIGTERM` al PID 1 di quel container, il master di php-fpm.

## Follow-up

- `push:retry` (`StartPushNotificationFromBatch`) e il criterio `batch_status` contiene `'failed'` di `push:retry-failed` sono inefficaci con i controlli anti-duplicato: decidere se riscriverli o toglierli.
- Pulizia di `ProcessPushNotification`: import non usati (`Throwable`, `Batch`), `$maxRetries` mai letto, numeri `999` e `600` senza nome.
- Canale di allerta (Slack, email o Sentry) per le notifiche non partite: in produzione non ce n'è nessuno.
- `SendBatchNotification` segna ogni batch `success` anche se FCM rifiuta l'invio (controllo commentato).
- Rimuovere nomi ed email degli utenti da `push_notifications.log`.
- Pipeline `Laravel PROD` / `Laravel DEV` ferme a `composer install` («lock file does not contain a compatible set of packages»), e `deploy_prod.sh` da adeguare ai container (oc:8843).
- Notifica ERSU #303 programmata per il 07/12/2027: probabile errore di anno del cliente.
