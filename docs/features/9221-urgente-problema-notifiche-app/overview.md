> Ticket: oc:9221
> Stato: approvata il 2026-12-22

# URGENTE: Problema notifiche app

## Cosa cambia

Le notifiche push programmate da Nova partono all'orario indicato anche quando molte sono
programmate alla stessa ora. La selezione dei destinatari passa da una query per utente a una
query sola, e uno scheduler recupera entro un'ora le notifiche che per qualunque motivo non sono
partite. Il codice delle push che oggi esiste solo sul server di produzione entra nel repo.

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
- <a id="r2"></a>**R2** — La selezione dei destinatari di una notifica ERSU richiede un numero di query che non cresce con il numero di utenti, e 8 notifiche ERSU programmate alla stessa ora completano la selezione entro il `timeout` del job.
- <a id="r3"></a>**R3** — Il job non invia una notifica già processata: esce se `status` è `true` o se `batch_status` non è vuoto, letti dal database al momento dell'esecuzione. Con zero destinatari la notifica è segnata come completata. Se la creazione del batch fallisce, i batch vengono eseguiti direttamente (comportamento oggi presente solo in produzione).
- <a id="r4"></a>**R4** — Ogni minuto lo scheduler recupera le notifiche con `status` `false`, `batch_status` vuoto e `schedule_date` compresa fra 60 e 10 minuti prima di adesso, e le invia. Non invia mai notifiche programmate da più di 60 minuti, né una notifica che un altro processo sta già inviando. Una notifica uscita dalla finestra senza essere partita produce una riga di livello `error` nel log di default, una sola volta.
- <a id="r5"></a>**R5** — I comandi `push:monitor` (con `--dry-run`) e `push:retry-failed` sono nel repo; `push:retry-failed` non reinvia notifiche con `status` `true`.
- <a id="r6"></a>**R6** — Prima del deploy, per ogni notifica ERSU ancora in coda (#310–345 non inviate), la nuova selezione è calcolata sui dati di produzione **senza inviare nulla e senza scrivere**, e il numero di destinatari è mostrato al dev accanto a quello della logica attuale.
- <a id="r7"></a>**R7** — Entro le 17:30 del 22/12/2026 la correzione è in produzione: il working tree del server corrisponde a `main` senza modifiche locali, la migration dell'indice è applicata e Horizon è riavviato, così i 29 job già in coda girano con il codice nuovo.

## Rischi

- **Deploy su un working tree modificato.** `git pull` si ferma sui file modificati in produzione. Mitigazione: il contenuto del server entra nel repo con questo lavoro ([R3](#r3), [R5](#r5)); al deploy si salva una copia dei file locali e si allinea il server a `main`, verificando con `git status` che non resti nulla.
- **Ritorno indietro.** Un `git revert` riporterebbe a un job senza controlli anti-duplicato, peggiore di quello di ieri. Mitigazione: prima del deploy i file locali del server e il loro diff si copiano in `/root/backup/oc9221-2026-12-22/`; il ritorno è checkout di `ae8f7b8` dei file toccati, ricopia dal backup e riavvio di `horizon-prod-pap`.
- **Pipeline di deploy rotta.** `laravel-prod-pipe.yml` lancia `deploy_prod.sh`, che il `CLAUDE.md` vieta e che fallisce dagli ultimi tre push su `main`. Mitigazione: il deploy si fa a mano nei container, con i passi scritti nel piano e confermati dal dev; il fallimento atteso della pipeline non va scambiato per un errore del lavoro.
- **Horizon con la classe vecchia.** Un worker già avviato non rilegge `ProcessPushNotification`. Mitigazione: `docker restart horizon-prod-pap`, non `horizon:terminate`: lanciato da `php-prod-pap` quest'ultimo manda `SIGTERM` al PID 1 di quel container, che è il master di php-fpm, e lascia Horizon con la classe vecchia. Dopo il riavvio si controlla che il PID 1 di `horizon-prod-pap` sia un processo nuovo.
- **Doppio invio fra job ritardato e `push:monitor`.** Mitigazione: margine di 10 minuti, controlli di [R3](#r3) letti dal database e un lock per notifica.
- **Tempo.** La scadenza è stasera alle 18:00. Se a metà pomeriggio la correzione non è pronta, si alzano solo `timeout` e `retry_after` come tampone, e il resto segue.

## Out of scope

- `SendBatchNotification` segna ogni batch `success` anche quando FCM rifiuta l'invio (controllo commentato): follow-up.
- `push_notifications.log` scrive nomi ed email degli utenti per zona: follow-up privacy.
- Correggere `deploy_prod.sh`, `launch_horizon.sh` e la pipeline di produzione: follow-up di oc:8843. `scripts/update_portapporta.sh`, presente solo sul server, resta fuori dal repo.
- Reinviare le 7 notifiche fallite il 21/12 e le 24 scadute dal 2024: decide il cliente. Secondo il dev, lo stesso messaggio è già ripetuto nelle notifiche programmate per i giorni successivi, a partire da stasera alle 18:00.
- La notifica ERSU programmata per il 07/12/2027: dato inserito dal cliente.
- Un canale di allerta (Slack, email, Sentry) per le notifiche non partite: in produzione oggi non ce n'è nessuno; follow-up (dev, 22/12/2026).
- Il recupero delle notifiche immediate (`schedule_date` vuoto): `push:monitor` guarda solo le notifiche programmate (dev, 22/12/2026).

## Moduli toccati

Previsti, tutti nel repo principale `webmappsrl/portapporta`:

- `app/Jobs/ProcessPushNotification.php`
- `app/Console/Commands/MonitorPushNotifications.php` (nuovo, dal server)
- `app/Console/Commands/RetryFailedPushNotifications.php` (nuovo, dal server)
- `app/Console/Kernel.php`
- `database/migrations/<data>_add_user_id_index_to_addresses_table.php` (nuovo)
- `config/horizon.php` o proprietà `$timeout` del job, se serve per [R2](#r2)
- `tests/Feature/` — test della selezione, dei controlli anti-duplicato e della finestra di `push:monitor`
