> Ticket: oc:9221
> Stato: chiusa il 2026-12-22 · approvata il 2026-12-22

# URGENTE: Problema notifiche app

## Cosa cambia

Le notifiche push programmate da Nova partono all'orario indicato anche quando molte sono
programmate alla stessa ora. La selezione dei destinatari passa da una query per utente a una
query sola, e uno scheduler recupera entro un'ora le notifiche che per qualunque motivo non sono
partite. Il codice delle push che esisteva solo sul server di produzione entra nel repo.

## Perché

Il 21/12/2026 alle 18:00 ERSU (company_id 1) aveva 8 notifiche programmate: ne è partita una
(#318), le altre 7 (#309, 319, 326, 330, 334, 338, 342) sono finite in `failed_jobs` con
`MaxAttemptsExceededException`. In coda ci sono altre 29 notifiche per il 22, 24, 28 e 31/12,
con 6-8 notifiche per orario: senza correzione falliscono allo stesso modo, a partire dalle
7 di stasera alle 18:00 (#311–317). Il cliente ha programmato correttamente: il guasto è nostro.

## Punto di partenza

- `App\Jobs\ProcessPushNotification::handle()` carica tutti gli utenti della company con
  `fcm_token` (ERSU: 17.861) e per ognuno esegue `Address::where('user_id', …)->first()`:
  17.861 query su `addresses` (34.093 righe), che oggi ha solo l'indice della primary key. Del
  primo indirizzo restituito, senza `orderBy`, controlla se `zone_id` è fra `zone_ids`.
- Horizon in produzione: `timeout` 60 s, `tries` 4, `maxProcesses` 10; redis `retry_after` 90 s.
  Il 21/12 l'unico job riuscito ha impiegato 58 s per la selezione; con 8 job in parallelo
  nessuno è rientrato nei 60 s.
- Sul server di produzione `ProcessPushNotification.php` è modificato e non committato
  (controlli anti-duplicato, caso zero destinatari, esecuzione diretta dei batch se
  `Bus::batch()->dispatch()` fallisce), e ci sono due comandi non tracciati:
  `push:monitor` (`MonitorPushNotifications`) e `push:retry-failed`
  (`RetryFailedPushNotifications`). `push:monitor` non è nello scheduler.
- `app/Console/Kernel.php` non schedula nulla che riguardi le push: l'invio dipende solo dal job
  ritardato messo in coda da `PushNotificationObserver::created()`.

## Requisiti

- <a id="r1"></a>**R1** — Un utente della company con `fcm_token` riceve la notifica se **almeno uno** dei suoi indirizzi ha `zone_id` fra le `zone_ids` della notifica; la riceve una volta sola, anche con più indirizzi in zona, e ogni token FCM compare una volta sola nell'invio.
  - Verifica: [PushNotificationRecipientsTest.php](../../../tests/Feature/PushNotificationRecipientsTest.php) › `test_user_with_one_address_in_zone_receives`
- <a id="r2"></a>**R2** — La selezione dei destinatari di una notifica ERSU richiede un numero di query che non cresce con il numero di utenti, e 8 notifiche ERSU programmate alla stessa ora completano la selezione entro il `timeout` del job.
  - Verifica: [PushNotificationRecipientsTest.php](../../../tests/Feature/PushNotificationRecipientsTest.php) › `test_query_count_does_not_grow_with_users`
  - Verifica: a mano — agente, 2026-12-22: misura mostrata al dev, 8 notifiche in parallelo sul database di produzione in 0,58 s, vedi [timing-report.md](timing-report.md)
- <a id="r3"></a>**R3** — Il job non invia una notifica già processata: esce se `status` è `true` o se `batch_status` non è vuoto, letti dal database al momento dell'esecuzione. Con zero destinatari la notifica è segnata come completata. Se la creazione del batch fallisce, i batch vengono eseguiti direttamente (comportamento oggi presente solo in produzione).
  - Verifica: [ProcessPushNotificationTest.php](../../../tests/Feature/ProcessPushNotificationTest.php) › `test_skips_when_lock_is_held`
- <a id="r4"></a>**R4** — Ogni minuto lo scheduler recupera le notifiche con `status` `false`, `batch_status` vuoto e `schedule_date` compresa fra 60 e 10 minuti prima di adesso, e le invia. Non invia mai notifiche programmate da più di 60 minuti, né una notifica che un altro processo sta già inviando. Una notifica uscita dalla finestra senza essere partita produce una riga di livello `error` nel log di default, una sola volta.
  - Verifica: [MonitorPushNotificationsTest.php](../../../tests/Feature/MonitorPushNotificationsTest.php) › `test_ignores_notification_scheduled_61_minutes_ago`
- <a id="r5"></a>**R5** — I comandi `push:monitor` (con `--dry-run`) e `push:retry-failed` sono nel repo; `push:retry-failed` non reinvia notifiche con `status` `true`.
  - Verifica: [RetryFailedPushNotificationsTest.php](../../../tests/Feature/RetryFailedPushNotificationsTest.php) › `test_does_not_resend_sent_notification_by_id`
- <a id="r6"></a>**R6** — Prima del deploy, per ogni notifica ERSU ancora in coda (#310–345 non inviate), la nuova selezione è calcolata sui dati di produzione **senza inviare nulla e senza scrivere**, e il numero di destinatari è mostrato al dev accanto a quello della logica attuale.
  - Verifica: a mano — agente, 2026-12-22: simulazione mostrata al dev, in sola lettura su `php-prod-pap`, tabella in [notes.md](notes.md#task-5-simulazione-sui-dati-di-produzione)
- <a id="r7"></a>**R7** — Entro le 17:30 del 22/12/2026 la correzione è in produzione: il working tree del server corrisponde a `main` senza modifiche locali, la migration dell'indice è applicata e Horizon è riavviato, così i 29 job già in coda girano con il codice nuovo.
  - Verifica: a mano — agente, 2026-12-22: deploy di `6a46213` alle 11:08 con backup, `git status` senza modifiche al codice, migration dell'indice applicata, `docker restart horizon-prod-pap` (PID 1 nuovo), `push:monitor` nello scheduler, 29 job ancora in coda (Task 6, Step 2–7 di [plan.md](plan.md))
  - Verifica: a mano — dev, 2026-12-22: invio delle #311–317 alle 18:00 controllato dal dev

## Rischi

- Superati con questo lavoro: il doppio invio fra job ritardato e `push:monitor` (lock per notifica e stato riletto dal database, [R3](#r3)) e il tempo della selezione ([R2](#r2), misure in [timing-report.md](timing-report.md)).
- Superati con il deploy del 22/12/2026: working tree di produzione modificato (ora corrisponde a `main`) e Horizon con la classe vecchia (riavviato con `docker restart horizon-prod-pap`; la regola è nel `CLAUDE.md`).
- Ancora aperti: la pipeline `Laravel PROD` ferma a `composer install`, quindi il deploy resta manuale (follow-up in [notes.md](notes.md)); il ritorno indietro resta possibile con il backup in `/root/backup/oc9221-2026-12-22/` finché il dev non decide di cancellarlo.

## Out of scope

- `SendBatchNotification` segna ogni batch `success` anche quando FCM rifiuta l'invio (controllo commentato): follow-up.
- `push_notifications.log` scrive nomi ed email degli utenti per zona: follow-up privacy.
- Correggere `deploy_prod.sh`, `launch_horizon.sh` e la pipeline di produzione: follow-up di oc:8843. `scripts/update_portapporta.sh`, presente solo sul server, resta fuori dal repo.
- Reinviare le 7 notifiche fallite il 21/12 e le 24 scadute dal 2024: decide il cliente. Secondo il dev, lo stesso messaggio è già ripetuto nelle notifiche programmate per i giorni successivi, a partire da stasera alle 18:00.
- La notifica ERSU programmata per il 07/12/2027: dato inserito dal cliente.
- Un canale di allerta (Slack, email, Sentry) per le notifiche non partite: in produzione al 22/12/2026 non ce n'è nessuno; follow-up (dev, 22/12/2026).
- Il recupero delle notifiche immediate (`schedule_date` vuoto): `push:monitor` guarda solo le notifiche programmate (dev, 22/12/2026).

## Moduli toccati

Tutti nel repo principale `webmappsrl/portapporta`:

- `app/Jobs/ProcessPushNotification.php`
- `app/Models/PushNotification.php`
- `app/Console/Commands/MonitorPushNotifications.php` (nuovo, dal server)
- `app/Console/Commands/RetryFailedPushNotifications.php` (nuovo, dal server)
- `app/Console/Kernel.php`
- `database/migrations/2026_12_22_000000_add_user_id_index_to_addresses_table.php` (nuovo)
- `tests/Feature/PushNotificationRecipientsTest.php`, `ProcessPushNotificationTest.php`, `MonitorPushNotificationsTest.php`, `RetryFailedPushNotificationsTest.php` (nuovi)
