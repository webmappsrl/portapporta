> Ticket: oc:9119
> Overview approvata il 2026-12-10 · impronta `f354bad309a28a16df40fceac1c0cd3add8ef041`

# Notes — Problema App: duplica calendario

## Modifiche ai requisiti

### 2026-12-10 — Anche con sovrapposizioni l'utente arriva alla copia
- **Requisito:** [R4](overview.md#r4)
- **Effetto:** modificato
- **Decide:** dev, dopo la review finale
- **Perché:** restando sulla detail view dell'originale, chi non legge il messaggio rosso pensa che
  non sia successo nulla, rilancia l'Action e crea un'altra copia sovrapposta.
- **Scartato:** restare sull'originale con il messaggio (comportamento precedente), per il motivo
  sopra.
- **Testo nuovo:**
  > Se il calendario nuovo ha date sovrapposte a un calendario con `CalendarItem` della stessa zona e
  > dello stesso tipo di utenza, la copia nasce comunque e l'utente vede un messaggio che nomina i
  > calendari in conflitto. Con o senza sovrapposizioni, l'utente arriva alla detail view del
  > calendario nuovo.
- **Test:** `test_overlap_creates_the_copy_and_names_the_conflicts` (ora controlla anche `visit`,
  fallito prima della modifica). Prova a mano: copia del 554 su zona 97 → detail view della 795
  con «Calendario #795 creato, ma si sovrappone a: … (#793)».

### 2026-12-10 — Guida per i gestori non ancora aggiornata
- **Requisito:** [R9](overview.md#r9)
- **Effetto:** non fatto
- **Decide:** dev («la guida si aggiorna prima di rispondere al cliente»; Task 7 del piano approvato:
  dopo il rilascio in produzione)
- **Perché:** la guida descrive una funzione che i gestori devono già trovare nel pannello: si
  aggiorna dopo il rilascio e prima della risposta al cliente su oc:9119. Fino ad allora il ticket
  non si chiude come `done` e la risposta al cliente non parte. È a carico del dev.

## Divergenze dal piano, task per task

### Task 1 — `DB_PASSWORD` locale generata
- **Piano:** `DB_PASSWORD=<locale>`, come se esistesse già.
- **Fatto:** era vuota; impostata una password casuale (il container Postgres non parte senza).

### Task 3 — `company_id` della copia e `canRun`
- **Piano:** `company_id = admin_company_id` dell'utente; nessun `canRun`.
- **Fatto:** `company_id` preso dal calendario di origine; `canRun` con la policy `update`.
- **Perché:** la review finale ha trovato che senza `canRun` l'endpoint delle actions mostrava, a un
  `company_admin`, i valori precompilati (nome, zona, tipo, date) dei calendari di altre company. Con
  la policy l'Action non compare sui calendari altrui e Nova la esegue solo su quelli modificabili.
  In una richiesta Nova l'hook `creating` di `Calendar::booted()` imposta comunque `company_id` alla
  company dell'utente: l'origine e l'utente coincidono per policy.
- **Test:** `test_action_is_not_offered_on_another_company_calendar`,
  `test_other_company_calendar_is_not_duplicated`.

### Task 6 — Nova locale servito con `php artisan serve`
- **Piano:** Nova su `http://127.0.0.1:8800`.
- **Fatto:** il compose espone la porta 8000 del container ma non avvia un server web: avviato
  `php artisan serve` nel container. Login con un utente di prova locale, non con l'account del
  cliente.

## Bug trovati

### 2026-12-10 — Valori di calendari di altre company nell'endpoint delle actions
- **Trovato da:** review finale (subagent a contesto pulito).
- **Cosa:** `GET /nova-api/calendars/actions?resourceId=<calendario di un'altra company>` restituiva
  l'Action con nome, zona, tipo e date di quel calendario nei valori precompilati: Nova carica il
  model senza policy e, senza `canRun`, `authorizedToRun` vale sempre `true`.
- **Correzione:** `canRun` con la policy `update` in `App\Nova\Calendar::actions()`.
- **Test:** `test_action_is_not_offered_on_another_company_calendar` (RED prima della correzione).

## Decisioni

### 2026-12-10 — Esecuzione in sessione, senza subagent
- **Decide:** dev
- **Perché:** scelta del dev all'approvazione del piano («vai in native»): i task li implementa la
  sessione principale con `superpowers:executing-plans`.

### 2026-12-10 — Ambiente locale allineato alla produzione
- **Decide:** dev
- **Perché:** rischio «Nova locale diverso da quello di produzione» dell'overview.
- `.env` locale: `APP_NAME=PortAPPorta`, `DB_HOST=db`, `REDIS_HOST=redis`, porte 9800/8800/5433,
  `MAIL_MAILER=log` (dal locale non deve partire nessuna email, regola del dev). `DB_PASSWORD` era
  vuota: impostata una password locale casuale.
- Nova in `vendor` riallineato a 4.29.4 con `composer install`.
- Database locale `pap` da `pg_dump --exclude-table-data=tickets` di produzione (61 MB, restore senza
  errori: 153 calendari ERSU, il 554 con 7 `CalendarItem`).
- Suite di partenza su `pap_test`: 261 test, tutti verdi. Nessun fallimento preesistente.
- **Scartato:** copia completa del database (34 GB, di cui 33 GB di `tickets`): la feature non tocca
  i ticket.

### 2026-12-10 — Prova a mano nel Nova locale (Task 6)
- **Chi:** Claude, via Chrome, sul Nova locale (`php artisan serve` nel container, porta 8800), con
  i dati copiati dalla produzione e un utente di prova locale `company_admin` di ERSU
  (`claude-9119@localhost.test`, esiste solo nel database locale).
- **[R1](overview.md#r1):** «Duplica calendario» c'è nel menu della detail view del 554 e nel menu della riga
  dell'index; il modal dalla riga è precompilato come quello della detail view.
- **[R2](overview.md#r2):** nome, zona («Pietrasanta - Località Marina di Pietrasanta»), tipo «Domestico», 29/06/2026 e
  30/08/2026 precompilati; la select delle zone ha 41 voci, tutte ERSU; quella dei tipi 6.
- **[R7](overview.md#r7):** conferma senza modifiche → «La copia ha la stessa zona, lo stesso tipo di utenza e le
  stesse date dell'originale: cambia almeno uno di questi valori.»; nessun calendario nuovo.
- **[R3](overview.md#r3) e [R4](overview.md#r4):** zona 97 e nome nuovo → si apre la detail view del calendario 793 con 7
  `CalendarItem`; giorni, frequenze, orari, `base_date` e `TrashType` identici al 554 (stessa
  impronta md5 sui 7 item). In zona 97 c'è già il calendario UD 786 (31/08/2026-27/06/2027), che
  non si sovrappone: nessun avviso, corretto.
- **[R5](overview.md#r5):** su `Calendar` il menu ha «Duplica calendario» ed «Elimina Risorsa», senza «Replicare»; sul
  `CalendarItem` 3911 «Replicare» c'è ancora.
- **[R8](overview.md#r8):** il filtro dei `CalendarItem` ha quattro voci distinte: 554, 791 e 792 (stesso nome, ora
  con zona e id) e la copia 793.
- Nessun errore in console né in `storage/logs/laravel.log`, nessuna mail.

## Follow-up

- `$fillable` di `CalendarItem` elenca `trash_type_id`, `company_id`, `start_date`, `stop_date`,
  colonne che non esistono (vedi [overview](overview.md), Out of scope).
- `BelongsTo` del calendario nel form di `CalendarItem` mostra solo il nome: con calendari omonimi
  non si distinguono.
- `isCollectionInProgress` filtra per zona e non per tipo di utenza.
- `relatableQuery` delle Resource non filtra per company nelle select `BelongsTo`.
- `db:restore` chiama `db:download`, che nel repo non esiste.
- «Duplica calendario» su un calendario per volta vale solo nell'interfaccia: una richiesta costruita
  a mano con più id (o `resources=all`) crea una copia sola, sempre nella propria company (review
  finale, M2).
- Il blocco della copia identica ([R7](overview.md#r7)) chiude il modal e i valori inseriti si
  perdono; un errore di validazione lo lascerebbe aperto (review finale).
- Nel confronto della copia identica gli id dell'origine non hanno un cast `(int)`: funziona perché
  pdo_pgsql li restituisce già interi (review finale).
- Rischio ancora aperto, dall'overview: **peso dell'index dei calendari**. I campi dell'Action si
  serializzano per ogni riga: le opzioni di zona e tipo di utenza si leggono una volta per richiesta
  (`test_index_reads_the_zone_and_user_type_options_once`), ma la lista delle 41 zone ERSU viaggia in
  ogni riga (circa 6 KB a riga, da un calcolo, non da una misura). Si rivaluta sull'uso reale; se
  pesa, l'Action si lascia solo nella detail view.
- Conseguenza accettata, dall'overview: **«Replicare» tolto dai calendari di tutte le company**, non
  solo di ERSU. «Duplica calendario» copre lo stesso caso, con in più i `CalendarItem`; la guida
  ([R9](overview.md#r9)) lo deve dire.
- Test instabile, preesistente e fuori da questo lavoro:
  `tests/Feature/Emails/TicketEmailViewsTest.php` › `partialRendersAccountEmailAndNameBeforeTariData`
  (riga 214, `assertStringContainsString($user->name, $html)`). È fallito 1 volta su 3 run nella
  review interna. Causa probabile: `faker->name()` può generare un apostrofo e Blade lo scrive
  come `&#039;` (`e()` usa `ENT_QUOTES`); confrontare con `e($user->name)` lo renderebbe stabile.
