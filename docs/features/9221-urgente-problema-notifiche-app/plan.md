> Ticket: oc:9221
> Stato: seguito, con 3 divergenze annotate in notes.md

# Notifiche push puntuali — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** le notifiche push programmate partono all'orario indicato anche quando molte cadono alla stessa ora, e quelle non partite si recuperano entro un'ora.

**Architecture:** il codice che oggi esiste solo in produzione entra nel repo così com'è (Task 1); poi la selezione dei destinatari diventa una query sola sul model (Task 2), il job prende un lock e rilegge lo stato dal database (Task 3), `push:monitor` si limita a una finestra e va nello scheduler (Task 4). Simulazione sui dati reali senza invio (Task 5), deploy manuale nei container (Task 6).

**Tech Stack:** Laravel 9, PHP 8.2 (container `wm-phpfpm:8.2.35-fpm`), PostgreSQL/PostGIS, Redis + Horizon, `Cache::lock` sul driver `file` (storage montato da `php-prod-pap` e `horizon-prod-pap`).

**Spec:** [overview.md](overview.md)

## Global Constraints

- Identificatori in inglese; commenti e log possono restare in italiano dove già lo sono.
- Nessun commit durante l'esecuzione: i blocchi `git commit` sono istruzioni per il dev.
- Test solo su `pap_test` (`docker exec php_PortAPPorta php artisan test`); `.env.testing` usa `QUEUE_CONNECTION=sync` e `CACHE_DRIVER=array`: creare le `PushNotification` dei test con `PushNotification::withoutEvents(...)`, altrimenti l'observer `created` esegue subito il job.
- Non cambiare nome, tipo o costruttore di `ProcessPushNotification::$pushNotification`: in redis ci sono 29 job serializzati con questa classe.
- Non toccare `timeout`/`tries` di Horizon né `retry_after`: il timeout deve restare sotto i 90 s di `retry_after`.
- In produzione: niente `deploy_prod.sh`/`launch_horizon.sh`; Horizon si riavvia con `docker restart horizon-prod-pap`, mai con `horizon:terminate` da `php-prod-pap`.
- Finestra di `push:monitor`: `schedule_date` fra **60** e **10** minuti prima di adesso.

## Review Focus

- `zone_ids` salvati come stringhe (`["95","94"]`, visto nel log di produzione): la query deve selezionare gli stessi utenti che con interi → test in Task 2.
- `status` può essere `null` oltre che `false` (colonna `nullable`): `push:monitor` deve considerarla non inviata → test in Task 4.
- Notifica con `zone_ids` vuoto o nullo: nessun destinatario, nessuna eccezione, `status=true` → test in Task 2 e 3.
- Due esecuzioni della stessa notifica in parallelo (job ritardato e `push:monitor`): una sola crea i batch → test in Task 3.
- Notifica programmata 61 minuti fa e mai partita: non si invia, una riga `error` → test in Task 4.

---

### Task 0: Rapporto sui tempi prima delle modifiche

Misura di partenza, in sola lettura sul database di produzione, prima di scrivere codice ([R2](overview.md#r2)). Script fuori dal repo, eseguito con `ssh pap 'docker exec -i php-prod-pap php' < <script>`.

**Files:**
- Create: `/private/tmp/claude-501/s/131741535912/scratchpad/timing-baseline.php`
- Create: `docs/features/9221-urgente-problema-notifiche-app/timing-report.md`

- [ ] **Step 1: logica attuale** — per la #311 (1 zona) esegue la selezione così come la fa il job (utenti con token, poi `Address::where('user_id', …)->first()` per ciascuno) e registra: tempo totale, numero di query, tempo medio per query, token trovati.
- [ ] **Step 2: piano di esecuzione** — `EXPLAIN (ANALYZE, BUFFERS)` della query per utente (`select * from addresses where user_id = ? limit 1`) e della query nuova di Task 2 per la #311 e la #307 (23 zone): atteso `Seq Scan on addresses` nella prima.
- [ ] **Step 3: query nuova** — per ognuna delle 29 notifiche in coda: zone, token, tempo; più le 8 notifiche di un orario eseguite in parallelo (8 processi `docker exec` lanciati insieme) con il tempo di ciascuna.
- [ ] **Step 4:** scrivere `timing-report.md` con tre tabelle (logica attuale, query nuova singola, query nuova in parallelo), data e ora della misura, carico del server (`uptime`) al momento della misura; mostrarlo al dev.

### Task 1: Codice di produzione nel repo, così com'è

Copia verbatim dal server, per avere una base su cui il diff dei task successivi si legga e un ritorno indietro fedele ([R3](overview.md#r3), [R5](overview.md#r5)). I tre file sono già scaricati in `/private/tmp/claude-501/s/131741535912/scratchpad/prod-push/`.

**Files:**
- Modify: `app/Jobs/ProcessPushNotification.php` (sostituito con la copia di produzione)
- Create: `app/Console/Commands/MonitorPushNotifications.php`
- Create: `app/Console/Commands/RetryFailedPushNotifications.php`

- [ ] **Step 1:** copiare i tre file dalla cartella scratchpad nei percorsi sopra.
- [ ] **Step 2:** verificare che siano identici a produzione: `ssh pap 'cd /var/www/html/portapporta && md5sum app/Jobs/ProcessPushNotification.php app/Console/Commands/MonitorPushNotifications.php app/Console/Commands/RetryFailedPushNotifications.php'` confrontato con `md5sum` locale. Atteso: hash uguali.
- [ ] **Step 3:** `docker exec php_PortAPPorta php artisan test` — atteso: stessi esiti di `main`.

### Task 2: Selezione dei destinatari con una query sola

[R1](overview.md#r1), [R2](overview.md#r2).

**Files:**
- Modify: `app/Models/PushNotification.php`
- Modify: `app/Jobs/ProcessPushNotification.php`
- Create: `database/migrations/2026_12_22_000000_add_user_id_index_to_addresses_table.php`
- Test: `tests/Feature/PushNotificationRecipientsTest.php`

**Interfaces:**
- Produces: `PushNotification::recipientTokens(): array` — token FCM distinti (lista indicizzata da 0) degli utenti con `fcm_token` non nullo, `app_company_id = company_id`, e almeno un `Address` con `zone_id` in `zone_ids`. `[]` se `zone_ids` è vuoto o nullo.

- [ ] **Step 1: test che falliscono**, `DatabaseTransactions` + `FeatureTestV2UtilsFunctions`, utenti e indirizzi con le factory:
  - `test_user_with_one_address_in_zone_receives` — utente con indirizzo fuori zona creato **prima** e indirizzo in zona creato dopo → il suo token è in `recipientTokens()`.
  - `test_user_without_address_in_zone_is_excluded`
  - `test_user_without_token_or_of_other_company_is_excluded`
  - `test_user_with_two_addresses_in_zone_appears_once` e `test_duplicate_token_appears_once` (due utenti con lo stesso `fcm_token`) → `assertSame(count(array_unique($t)), count($t))`.
  - `test_string_zone_ids_select_same_users` — `zone_ids` = `[(string) $zone->id]` dà lo stesso risultato di `[$zone->id]`.
  - `test_empty_zone_ids_returns_empty_array` — `[]` e `null`.
  - `test_query_count_does_not_grow_with_users` — con `DB::enableQueryLog()`, il numero di query di `recipientTokens()` con 2 utenti è uguale a quello con 20.
- [ ] **Step 2:** `docker exec php_PortAPPorta php artisan test --filter=PushNotificationRecipientsTest` — atteso: FAIL, metodo inesistente.
- [ ] **Step 3: implementare `recipientTokens()`** con `User::query()->whereNotNull('fcm_token')->where('app_company_id', …)->whereExists(<addresses.user_id = users.id e addresses.zone_id in zone_ids>)->distinct()->pluck('fcm_token')->values()->all()`.
- [ ] **Step 4:** in `ProcessPushNotification::handle()` sostituire caricamento utenti, `filter` e `$usersByZone` con `$fcmTokens = $this->pushNotification->recipientTokens();`. Le righe `Zone N: <nomi>` del log spariscono (la query non produce più i nomi); resta `Total tokens to send`. Il resto della copia di produzione non cambia.
- [ ] **Step 5: migration** `addresses`: `$table->index('user_id')` in `up()`, `$table->dropIndex(['user_id'])` in `down()`.
- [ ] **Step 6:** `docker exec php_PortAPPorta php artisan migrate` su locale, poi i test del file — atteso: PASS.
- [ ] **Step 7 (commit, a cura del dev):** `fix(oc:9221): selezione destinatari push con una query sola e indice su addresses.user_id`

### Task 3: Il job non processa due volte la stessa notifica

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3-il-job-non-processa-due-volte-la-stessa-notifica)

[R3](overview.md#r3).

**Files:**
- Modify: `app/Jobs/ProcessPushNotification.php`
- Test: `tests/Feature/ProcessPushNotificationTest.php`

**Interfaces:**
- Consumes: `PushNotification::recipientTokens()` (Task 2).
- Produces: `ProcessPushNotification::handle()` invariata nella firma; lock `Cache::lock("push-notification:{id}", 600)`.

- [ ] **Step 1: test che falliscono**, con `Bus::fake()`:
  - `test_skips_when_status_is_true_in_database` — il model passato al job ha `status=false`, ma nel database la riga ha `status=true` → `Bus::assertNothingBatched()`.
  - `test_skips_when_batch_status_is_not_empty_in_database` — stesso schema con `batch_status=['success']`.
  - `test_skips_when_lock_is_held` — `Cache::lock("push-notification:{$id}", 600)->get()` preso prima → nessun batch.
  - `test_zero_recipients_marks_completed` — `status === true`, `batch_status === []`, nessun batch.
  - `test_dispatches_one_batch_per_999_tokens` — 1.000 utenti in zona → `Bus::assertBatched(fn ($b) => $b->jobs->count() === 2)` e `batch_status` = `['failed','failed']`.
- [ ] **Step 2:** eseguire il file — atteso: FAIL sui primi tre.
- [ ] **Step 3:** in `handle()`: `$this->pushNotification->refresh()` prima dei controlli anti-duplicato; poi `Cache::lock(...)->get()` — se non preso, warning nel log e `return`; dentro il lock, `refresh()` e controlli ripetuti; rilascio in `finally`.
- [ ] **Step 4:** eseguire il file e l'intera suite — atteso: PASS.
- [ ] **Step 5 (commit, a cura del dev):** `fix(oc:9221): lock e stato riletto dal database in ProcessPushNotification`

### Task 4: `push:monitor` con finestra di recupero, nello scheduler

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-4-pushmonitor-con-finestra-di-recupero-nello-scheduler)

[R4](overview.md#r4), [R5](overview.md#r5).

**Files:**
- Modify: `app/Console/Commands/MonitorPushNotifications.php`
- Modify: `app/Console/Kernel.php`
- Test: `tests/Feature/MonitorPushNotificationsTest.php`

**Interfaces:**
- Consumes: `ProcessPushNotification::handle()` (Task 3), chiamata direttamente come già fa il comando.
- Produces: `push:monitor [--dry-run]` schedulato `->everyMinute()->withoutOverlapping()`.

- [ ] **Step 1: test che falliscono**, con `Carbon::setTestNow()` e `Bus::fake()`:
  - `test_recovers_notification_scheduled_30_minutes_ago` — un batch creato.
  - `test_ignores_notification_scheduled_5_minutes_ago` (margine) e `test_ignores_notification_scheduled_61_minutes_ago` (fuori finestra).
  - `test_treats_null_status_as_not_sent`.
  - `test_ignores_null_schedule_date` (notifiche immediate, fuori scope).
  - `test_logs_error_once_for_expired_notification` — `Log::shouldReceive('error')->once()` quando `schedule_date` è fra 61 e 60 minuti fa e la notifica non è partita; nessun `error` a 30 e a 62 minuti.
  - `test_dry_run_sends_nothing`.
  - `test_monitor_is_scheduled_every_minute` — l'evento `push:monitor` è in `app(Schedule::class)->events()` con espressione `* * * * *`.
- [ ] **Step 2:** eseguire il file — atteso: FAIL.
- [ ] **Step 3:** query del comando: `status` false o null, `batch_status` null o `'[]'`, `schedule_date` fra `now()->subMinutes(60)` e `now()->subMinutes(10)`. Seconda query per il log: stesse condizioni con `schedule_date` fra `subMinutes(61)` e `subMinutes(60)` → `Log::error(...)` sul canale di default con id e titolo.
- [ ] **Step 4:** in `Kernel::schedule()` aggiungere `$schedule->command('push:monitor')->everyMinute()->withoutOverlapping();`.
- [ ] **Step 5:** eseguire il file e l'intera suite — atteso: PASS.
- [ ] **Step 6 (commit, a cura del dev):** `fix(oc:9221): push:monitor recupera le notifiche non partite entro un'ora`

### Task 5: Simulazione sui dati di produzione, senza invio

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-5-simulazione-sui-dati-di-produzione)

[R6](overview.md#r6). Script fuori dal repo, eseguito in sola lettura.

**Files:**
- Create: `/private/tmp/claude-501/s/131741535912/scratchpad/simulate-recipients.php`

- [ ] **Step 1:** lo script fa il bootstrap di Laravel e, per ogni `PushNotification` con `status` non true e `schedule_date >= now()`, stampa: id, `schedule_date`, numero di zone, destinatari con la **logica vecchia** (primo indirizzo per `id` più basso, calcolato in memoria con una query sola su `addresses` degli utenti della company), destinatari con la **query nuova** (stessa SQL di `recipientTokens()`), tempo della query nuova. Nessuna scrittura, nessuna chiamata FCM.
- [ ] **Step 2:** `ssh pap 'docker exec -i php-prod-pap php' < simulate-recipients.php` — atteso: una riga per ciascuna delle 29 notifiche in coda, nuova ≥ vecchia, tempo < 1 s.
- [ ] **Step 3:** mostrare la tabella al dev e riportarla in `notes.md`.

### Task 6: Deploy in produzione entro le 17:30

[R7](overview.md#r7). Ogni comando sul server si mostra al dev e si esegue dopo il suo ok. La pipeline `Laravel PROD` fallisce a `composer install` («lock file does not contain a compatible set of packages») prima di arrivare a `deploy_prod.sh`: il push su `main` non fa nessun deploy automatico.

- [ ] **Step 1:** merge del lavoro su `main` secondo il flusso che il dev indica (PR su `develop`, poi `develop` → `main`).
- [ ] **Step 2: backup** sul server: `mkdir -p /root/backup/oc9221-2026-12-22 && cd /var/www/html/portapporta && git diff > /root/backup/oc9221-2026-12-22/prod.diff && cp --parents app/Jobs/ProcessPushNotification.php app/Console/Commands/MonitorPushNotifications.php app/Console/Commands/RetryFailedPushNotifications.php /root/backup/oc9221-2026-12-22/`.
- [ ] **Step 3:** liberare il working tree: `git checkout -- app/Jobs/ProcessPushNotification.php && rm app/Console/Commands/MonitorPushNotifications.php app/Console/Commands/RetryFailedPushNotifications.php` (sono nel backup e arrivano da `main`).
- [ ] **Step 4:** `git pull --ff-only origin main`; `git status --short` — atteso: solo `scripts/update_portapporta.sh` non tracciato e i due cambi di permessi già presenti.
- [ ] **Step 5:** `docker exec php-prod-pap php artisan migrate:status | tail -3` (atteso: solo `2026_12_22_000000_add_user_id_index_to_addresses_table` pendente), poi `docker exec php-prod-pap php artisan migrate --force` e `docker exec php-prod-pap php artisan optimize:clear`.
- [ ] **Step 6:** `docker restart horizon-prod-pap`; poi `docker exec horizon-prod-pap ps -o pid,lstart,cmd | head -2` (atteso: avvio del PID 1 successivo al restart) e `docker exec horizon-prod-pap php artisan horizon:status` (atteso: `running`).
- [ ] **Step 7: controlli** — `docker exec php-prod-pap php artisan schedule:list` contiene `push:monitor` ogni minuto; `docker exec php-prod-pap php artisan push:monitor --dry-run` non trova notifiche; conteggio di `queues:default:delayed` in redis uguale a prima del deploy (29); `recipientTokens()` della #311 uguale al valore della simulazione.
- [x] **Step 7bis: misura dopo il deploy** — rilanciare gli Step 2 e 3 di Task 0 (con l'indice ora presente) e aggiungere a `timing-report.md` la colonna «dopo il deploy».
- [ ] **Step 8: alle 18:00** — `tail -f storage/logs/push_notifications.log` sul server; entro le 18:02 le #311–317 hanno `status=true` e `batch_status` tutto `success`.
- [ ] **Ritorno indietro (solo se serve):** `git checkout ae8f7b8 -- app/Jobs/ProcessPushNotification.php app/Console/Kernel.php app/Models/PushNotification.php`, ricopia dei file da `/root/backup/oc9221-2026-12-22/`, rimozione di `app/Console/Commands/*PushNotifications.php` se il backup non li ha, `docker restart horizon-prod-pap`. L'indice resta.
- [ ] **Step 9 (dopo l'ok del dev):** quando il dev conferma che il ritorno non serve più, `rm -rf /root/backup/oc9221-2026-12-22`.
