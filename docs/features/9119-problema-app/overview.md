> Ticket: oc:9119
> Stato: approvata il 2026-12-10

# Problema App: duplica calendario

## Cosa cambia

Nel pannello Nova, un `company_admin` può duplicare un calendario della propria company con tutti i
suoi `CalendarItem` e i relativi `TrashType`, scegliendo nome, zona, tipo di utenza e date del
calendario nuovo. Il pulsante «Replicare» di Nova sulla Resource `Calendar`, che oggi crea un
calendario senza `CalendarItem`, non è più disponibile. Il filtro per calendario della Resource
`CalendarItem` distingue i calendari con lo stesso nome, e la guida per i gestori spiega la copia.

## Perché

ERSU (ufficio URP) vuole che le utenze domestiche della zona «Pietrasanta - Utenza balneare»
vedano lo stesso calendario del 554 «Marina di Pietrasanta (UD) Pietrasanta - Alta Stagione
(Luglio, Agosto)», zona «Pietrasanta - Località Marina di Pietrasanta». Oggi per farlo deve
reinserire a mano ogni `CalendarItem` con i suoi `TrashType`: «Replicare» copia solo nome, zona,
tipo di utenza e date. Il 10/12/2026 alle 08:20 il suo tentativo ha prodotto in produzione due
calendari senza `CalendarItem`, il 791 e il 792.

Allo scrum del 10/12/2026 il team ha deciso di automatizzare la copia con un'azione «duplica»,
senza obiezioni.

Il caso non è isolato. Dei 151 calendari ERSU con `CalendarItem` in produzione, 97 stanno in 31
gruppi di calendari con `CalendarItem` identici (giorno, frequenza, orari, `TrashType`). In 21 gruppi
i calendari stanno su zone diverse, in 20 hanno date diverse e in 3 hanno tipo di utenza diverso.

## Punto di partenza

- Un calendario completo è fatto di una riga di `calendars` (`name`, `zone_id`, `user_type_id`,
  `start_date`, `stop_date`, `company_id`), delle sue righe di `calendar_items` (`day_of_week`,
  `frequency`, `start_time`, `stop_time`, `base_date`, `calendar_id`) e, per ognuna, delle righe del
  pivot `calendar_item_trash_type` ([CalendarItem.php](../../../app/Models/CalendarItem.php) ›
  `trashTypes`): i `TrashType` di un `CalendarItem` stanno solo nel pivot. `start_date` e `stop_date`
  di `calendars` sono `NOT NULL`. Ci sono solo foreign key con cascade: nessun `unique`.
- Il `$fillable` di `CalendarItem` elenca anche `trash_type_id`, `company_id`, `start_date` e
  `stop_date`, colonne che non esistono né nelle migration né in produzione (`\d calendar_items`).
- La Resource `Calendar` non ha Action (`actions()` restituisce `[]`,
  [Calendar.php](../../../app/Nova/Calendar.php)). La Replicate è quella standard di Nova e copia
  solo gli attributi del model (`vendor/laravel/nova/src/Resource.php` › `replicate`). Al salvataggio
  Nova non conosce più il calendario di origine: `fromResourceId` lo leggono solo
  `CreationFieldController` e `CreationFieldSyncController`, che precompilano il form.
- `CalendarPolicy` non ha il metodo `replicate`. Per questo Nova mostra «Replicare» a chi può creare e
  modificare il calendario (`vendor/laravel/nova/src/Authorizable.php` › `authorizedToReplicate`),
  cioè ai `company_admin` di ogni company ([CalendarPolicy.php](../../../app/Policies/CalendarPolicy.php)).
- `Calendar::booted` imposta `company_id` sulla company dell'utente autenticato alla creazione
  ([Calendar.php](../../../app/Models/Calendar.php)).
- `CalendarController::v1IndexByZone` prende tutti i calendari della zona (e del tipo di utenza, se
  richiesto) con `start_date` non successiva alla data di inizio, e somma le loro raccolte con
  `array_merge_recursive`. Né Nova né il database controllano le sovrapposizioni: oggi in produzione
  8 coppie di calendari ERSU con `CalendarItem` hanno stessa zona, stesso tipo di utenza e date
  sovrapposte (4 ancora valide), 3 delle quali di un solo giorno fra stagioni consecutive.
- `CalendarItemAdvancedReplicateAction` duplica singoli `CalendarItem` dentro lo stesso calendario,
  solo inline sulla Resource `CalendarItem`, con campi a opzioni fisse.
- Nova serializza le Action di ogni riga dell'index insieme ai loro campi
  (`vendor/laravel/nova/src/Resource.php` › `serializeForIndex`, `Actions/Action.php` ›
  `jsonSerialize`): i campi di un'Action inline si calcolano per ogni riga a ogni caricamento.
- `CalendarItemsCalendarFilter::options` usa il nome del calendario come chiave
  ([CalendarItemsCalendarFilter.php](../../../app/Nova/Filters/CalendarItemsCalendarFilter.php)):
  calendari con lo stesso nome diventano una sola opzione. ERSU ha 18 nomi usati da più calendari.
- Il `relatableQuery` delle Resource non filtra per company: `app/Nova/Resource.php` › `relatableQuery`
  chiama il parent, che restituisce la query invariata. In produzione nessun calendario ha una zona o un
  tipo di utenza di un'altra company (0 e 0).
- Lingua di default `it`, fallback `en` (`config/app.php`). Le etichette dell'app hanno chiave inglese
  e traduzione in `lang/vendor/nova/it.json` (per esempio «Create calendar» → «Crea calendario»).
  Esiste solo `lang/en/validation.php`: i messaggi di validazione standard sono in inglese in tutto il
  pannello.
- `composer.lock` e la produzione usano Nova 4.29.4; il `vendor` di questa macchina ha la 4.26.3.
- La guida per i gestori è un Google Doc
  (`docs.google.com/document/d/1Mnfq-cLNA01itQR_soZzOKmjRc8B1Pn5xQUb-n3JxD0`), citata nella risposta
  al cliente di oc:9113; nel repo non c'è `docs/guide/`.

## Requisiti

- <a id="r1"></a>**R1** — Un `company_admin` può lanciare «Duplica calendario» su un calendario della
  propria company, dalla detail view e dalla riga dell'index della Resource `Calendar`. L'Action
  lavora su un calendario per volta.
- <a id="r2"></a>**R2** — Il modal dell'Action chiede nome, zona, tipo di utenza, data di inizio e
  data di fine, tutti obbligatori e precompilati con i valori del calendario di origine. Zona e tipo
  di utenza si scelgono solo fra quelli della company dell'utente.
- <a id="r3"></a>**R3** — Alla conferma nasce un calendario nuovo con i valori del modal e la company
  dell'utente. Il calendario nuovo ha una copia di ogni `CalendarItem` dell'originale, con gli stessi
  `day_of_week`, `frequency`, `start_time`, `stop_time`, `base_date` e `TrashType` del pivot. Il
  calendario di origine resta invariato. Se la copia fallisce a metà, non resta nessun calendario
  nuovo.
- <a id="r4"></a>**R4** — Se il calendario nuovo ha date sovrapposte a un calendario con `CalendarItem`
  della stessa zona e dello stesso tipo di utenza, la copia nasce comunque e l'utente vede un
  messaggio che nomina i calendari in conflitto. Senza sovrapposizioni, l'utente arriva alla detail
  view del calendario nuovo.
- <a id="r5"></a>**R5** — «Replicare» non compare più sulla Resource `Calendar`; sulla Resource
  `CalendarItem` resta disponibile.
- <a id="r6"></a>**R6** — Il nome dell'Action, le etichette dei suoi campi e i messaggi scritti per
  l'Action compaiono in italiano nel pannello.
- <a id="r7"></a>**R7** — Se zona, tipo di utenza, data di inizio e data di fine sono tutte uguali a
  quelle del calendario di origine, la copia non nasce e l'utente vede un messaggio che chiede di
  cambiarne almeno una.
- <a id="r8"></a>**R8** — Nel filtro per calendario della Resource `CalendarItem` ogni calendario ha la
  sua opzione, con nome, zona e id, anche quando più calendari hanno lo stesso nome.
- <a id="r9"></a>**R9** — La guida per i gestori spiega come duplicare un calendario, ed è aggiornata
  prima della risposta al cliente su oc:9119.

## Rischi

- **Copia identica sopra l'origine.** Con i campi precompilati, una conferma senza modifiche
  creerebbe un calendario identico nella stessa zona: è lo schema di 791 e 792, e con i
  `CalendarItem` del 554 i 2147 indirizzi della zona 94 con tipo 5 vedrebbero ogni raccolta due
  volte. Mitigato da [R7](#r7); le altre sovrapposizioni restano possibili, con il messaggio di
  [R4](#r4), perché le stagioni consecutive con un giorno in comune sono un uso reale.
- **Peso dell'index dei calendari.** I campi dell'Action si calcolano per ogni riga: le opzioni di
  zona e tipo di utenza si leggono una volta per richiesta, ma la lista delle 41 zone ERSU viaggia
  in ogni riga (circa 6 KB a riga, da un calcolo, non da una misura). Si rivaluta sull'uso reale;
  se pesa, l'Action si lascia solo nella detail view.
- **Nova locale diverso da quello di produzione.** I test girerebbero sulla 4.26.3 mentre la
  produzione ha la 4.29.4. Mitigato dal primo task del piano: setup locale, `composer install` dal
  `composer.lock` e copia del database di produzione senza i dati di `tickets` (159 MB invece di
  34 GB).
- **«Replicare» tolto per tutte le company**, non solo per ERSU: «Duplica calendario» copre lo
  stesso caso, con in più i `CalendarItem`.

## Out of scope

- Copia di più calendari insieme verso la stessa zona: l'Action lavora su un calendario per volta.
- Controllo che il tipo di utenza scelto sia collegato alla zona (`user_type_zone`): oggi in
  produzione c'è un solo calendario ERSU con `CalendarItem` in questa situazione.
- Filtro per company nelle select `BelongsTo` del form standard di `Calendar` (`relatableQuery`).
- `BelongsTo` del calendario nel form di `CalendarItem`, che mostra solo il nome.
- `$fillable` di `CalendarItem` con quattro colonne che non esistono.
- `isCollectionInProgress` filtra per zona e non per tipo di utenza: nelle zone balneari, che da
  oc:9113 hanno anche UD, i ritiri UD bloccano le segnalazioni di mancato ritiro anche dei Balneare.
- Traduzione italiana dei messaggi di validazione standard (`lang/it/validation.php`).
- Cancellazione dei calendari vuoti 791 e 792 di ERSU: è un'operazione sui dati del cliente, da
  concordare con lui nella risposta al ticket.

## Moduli toccati

Previsti, nel repo `portapporta`:

- `app/Nova/Actions/CalendarDuplicateAction.php` (nuovo)
- `app/Nova/Calendar.php` (registrazione dell'Action)
- `app/Policies/CalendarPolicy.php` (metodo `replicate`)
- `app/Nova/Filters/CalendarItemsCalendarFilter.php` (opzioni)
- `lang/vendor/nova/it.json` (traduzioni)
- `tests/Feature/` (test nuovi sull'Action, sulla policy e sul filtro)

Fuori dal repo: la guida per i gestori (Google Doc).
