# Invio delle notifiche push programmate

## Come funziona oggi

> In produzione dal deploy di oc:9221 del 22/12/2026: questa riga si toglie con il push successivo al deploy.

- Il gestore crea la notifica dalla Resource Nova `PushNotification`: titolo, messaggio, zone, `schedule_date` (vuota = invio immediato).
- `PushNotificationObserver::created()` mette in coda `ProcessPushNotification` con `->delay($pushNotification->schedule_date)`. Modificare `schedule_date` dopo la creazione **non** riprogramma il job.
- `ProcessPushNotification::handle()` rilegge la notifica dal database ed esce se `status` è `true` o se `batch_status` non è vuoto; poi prende `Cache::lock("push-notification:{id}", 600)` e rifà il controllo. I destinatari vengono da `PushNotification::recipientTokens()`: token FCM distinti degli utenti della company con **almeno un** indirizzo in una delle zone, con una query sola. I token sono divisi in batch da 999, mandati come catena di `SendBatchNotification` dentro un `Bus::batch`.
- `push:monitor` gira ogni minuto (`withoutOverlapping(5)`) e recupera le notifiche con `status` false o nullo, `batch_status` vuoto e `schedule_date` fra 60 e 10 minuti fa. Quelle che escono dalla finestra senza partire producono al più una riga `error` nel log di default: il controllo guarda una fascia di un minuto, e se in quel minuto il comando non gira non resta traccia. Le notifiche immediate non sono recuperate.
- `push:retry-failed` rimanda a mano notifiche con `status` false e `schedule_date` già passata; `--id` per notifiche precise, altrimenti quelle create negli ultimi 7 giorni (`--days`). Limiti: esclude le notifiche immediate (nessun comando le recupera), e il job salta quelle con `batch_status` non vuoto. `push:retry` (`StartPushNotificationFromBatch`) non invia più nulla per lo stesso motivo (follow-up in [notes.md](../features/9221-urgente-problema-notifiche-app/notes.md)).
- Il lock usa la cache `file`: funziona fra scheduler (`php-prod-pap`) e Horizon (`horizon-prod-pap`) perché tutti e due montano la stessa cartella del progetto e girano come `www-data`.
- Vincoli: timeout del job 60 s, `tries` 4, `retry_after` 90 s; il timeout deve restare sotto `retry_after`, altrimenti redis rimette in coda un job ancora in esecuzione.

## Perché così

- **Una query sola per i destinatari** (oc:9221): con una query `Address` per utente e nessun indice su `addresses.user_id`, la selezione di una notifica ERSU (17.861 utenti con token) durava 45 s a server scarico; il 21/12/2026, con 8 notifiche alla stessa ora, 7 sono fallite per timeout. La query unica dura meno di 0,1 s anche con 8 notifiche in parallelo. Misure in [timing-report.md](../features/9221-urgente-problema-notifiche-app/timing-report.md).
- **Almeno un indirizzo in zona** (oc:9221): chi ha un indirizzo nella zona è interessato alla variazione di quel servizio.
- **Lock per notifica e stato riletto dal database** (oc:9221): il job ritardato, i suoi retry e `push:monitor` possono toccare la stessa notifica; una push inviata due volte non si ritira.
- **Finestra di recupero 60/10 minuti** (oc:9221): il margine di 10 minuti lascia finire il job normale; oltre un'ora un avviso sul ritiro rifiuti arriverebbe troppo lontano dall'orario scelto dal gestore.
- **Notifiche immediate escluse dal recupero** (oc:9221): scelta del dev.

## Come ci siamo arrivati

- **Codice solo sul server di produzione** (fino a oc:9221, superato): controlli anti-duplicato nel job e i comandi `push:monitor`, `push:retry-failed` esistevano solo come modifiche non committate in produzione, da ottobre 2025 / gennaio 2026. `push:monitor` non era schedulato e, così com'era, avrebbe inviato tutte le notifiche scadute dal 2024. Sono entrati nel repo con oc:9221.
- **Primo indirizzo dell'utente** (superato da oc:9221): il job guardava solo `Address::where('user_id', …)->first()`, senza ordine, quindi un utente con più indirizzi poteva non ricevere la notifica della zona di un indirizzo diverso dal primo.
- **Alzare solo `timeout` e `retry_after`** (scartato in oc:9221): avrebbe lasciato una selezione da 45 s per notifica e il rischio di riesecuzioni sovrapposte.
