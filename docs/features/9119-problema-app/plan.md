> Ticket: oc:9119
> Stato: seguito, con 3 divergenze annotate in notes.md; Task 7 (guida) non fatto, a carico del dev

# Duplica calendario — piano di implementazione

> **Per chi esegue:** sub-skill richiesta `superpowers:subagent-driven-development` (consigliata) o
> `superpowers:executing-plans`. I passi usano le checkbox (`- [ ]`).
> **Nessun commit durante l'esecuzione:** i passi «Commit» sono istruzioni testuali per il messaggio
> che il dev userà; non eseguire `git add`, `git commit` o `git push`. Il primo commit lo fa il dev.

**Obiettivo:** un'Action Nova «Duplica calendario» che copia un `Calendar` con tutti i suoi
`CalendarItem` e i `TrashType` del pivot, più la rimozione di «Replicare» da `Calendar`, il filtro
dei `CalendarItem` che distingue i calendari omonimi e la guida per i gestori aggiornata.

**Architettura:** la copia vive nel model (`Calendar::duplicate()`, in una transazione), così si testa
senza Nova; l'Action `CalendarDuplicateAction` costruisce il modal, valida, blocca la copia identica,
chiama il model e sceglie la risposta (`Action::visit` o `Action::danger`). La policy toglie la
Replicate; il filtro cambia solo le etichette delle opzioni.

**Stack:** Laravel 9, PHP 8.2, Nova 4.29.4, PostgreSQL 16 + PostGIS in locale (12 in produzione),
PHPUnit.

**Spec:** [overview.md](overview.md)

## Vincoli globali

- Nessuna migration: lo schema non cambia. `calendar_items` ha solo `day_of_week`, `frequency`,
  `start_time`, `stop_time`, `base_date`, `calendar_id` (più `id` e timestamp); i `TrashType` stanno
  nel pivot `calendar_item_trash_type`. Non scrivere mai `trash_type_id`, `company_id`, `start_date`,
  `stop_date` su un `CalendarItem`.
- I test girano solo su `pap_test` (guard in `tests/TestCase.php`), con
  `docker exec php_PortAPPorta php artisan test`.
- Tutti i file del lavoro, dati Docker e dump compresi, stanno su `/Volumes/WebmappDev`.
- Identificatori sempre in inglese; italiano solo in commenti, documenti e traduzioni.
- Testi dell'app: chiave inglese in `__()`, traduzione italiana in `lang/vendor/nova/it.json` (è lì che
  stanno «Create calendar» → «Crea calendario» e simili).
- `CalendarItemAdvancedReplicateAction` e la Replicate di `CalendarItem` non si toccano.

## Focus per la review

1. Action lanciata con l'id di un calendario di un'altra company (richiesta costruita a mano): nessuna
   copia. Test in Task 3.
2. `stop_date` precedente a `start_date`: errore di validazione, nessuna copia. Test in Task 3.
3. Zona o tipo di utenza di un'altra company inviati nella richiesta: errore di validazione. Test in
   Task 3.
4. Calendario di origine senza `CalendarItem` (come 791 e 792): la copia nasce vuota, senza errori.
   Test in Task 2.
5. `CalendarItem` quindicinale (`biweekly`) con `base_date`: la `base_date` si copia identica,
   altrimenti la cadenza si sfasa. Test in Task 2.

---

### Task 1: Ambiente locale allineato alla produzione

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1--db_password-locale-generata)

Serve al rischio «Nova locale diverso da quello di produzione» dell'overview. Si lavora sul
`.env` locale del dev (non committato): ogni modifica al `.env` va mostrata al dev prima di salvarla.

**File:**
- Modifica (locale, non committato): `.env`
- Crea (locale, non committato): `.env.testing`
- Crea (locale, ignorato da git): `storage/app/database/last-dump.sql`
- Crea (locale, ignorato da git): `docker/volumes/postgresql/data/`

- [ ] **Passo 1: variabili Docker nel `.env`**, come in `docs/howto/test-locale.md`:
  `APP_NAME=PortAPPorta` (i container diventano `php_PortAPPorta`, `postgres_PortAPPorta`, come nel
  `CLAUDE.md`), `DOCKER_PROJECT_DIR_NAME=portapporta`, `DOCKER_PHP_PORT=9800`,
  `DOCKER_SERVE_PORT=8800`, `DOCKER_PSQL_PORT=5433` (liberi al 2026-12-10; `postgres-forestas` usa
  5500), `DB_HOST=db`, `DB_PORT=5432`, `DB_DATABASE=pap`, `DB_PASSWORD=<locale>`.
- [ ] **Passo 2: avvio dei container** dalla root del repo: `docker compose up -d php db redis`.
  Verifica: `docker ps` mostra `php_PortAPPorta`, `postgres_PortAPPorta`, `redis_PortAPPorta`, e
  `docker inspect postgres_PortAPPorta` monta
  `/Volumes/WebmappDev/Sites/Webmapp/portapporta/docker/volumes/postgresql/data`.
- [ ] **Passo 3: `vendor` allineato al `composer.lock`**:
  `docker exec php_PortAPPorta composer install`. Verifica:
  `docker exec php_PortAPPorta composer show laravel/nova | grep versions` → `4.29.4`.
- [ ] **Passo 4: dump di produzione senza i dati di `tickets`**, in sola lettura sul server:
  `pg_dump --no-owner --no-privileges --exclude-table-data=tickets pap` eseguito sul server di
  produzione, con la password letta lì e mai stampata, salvato in `storage/app/database/last-dump.sql`. Verifica: file di
  circa 150–200 MB.
- [ ] **Passo 5: ripristino nel database locale `pap`** tramite il container Postgres:
  `dropdb`/`createdb pap`, `CREATE EXTENSION IF NOT EXISTS postgis`, poi
  `docker exec -i postgres_PortAPPorta psql -U <DB_USERNAME> -d pap < storage/app/database/last-dump.sql`.
  Verifica: `select count(*) from calendars where company_id = 1` → 153 (valore di produzione del
  2026-12-10, al netto di calendari creati dopo); `select count(*) from calendar_items where calendar_id = 554` → 7.
- [ ] **Passo 6: database di test** come in `docs/howto/test-locale.md` (passi 3–5): `pap_test` con
  PostGIS, `.env.testing` con `MAIL_MAILER=array`, `php artisan migrate --env=testing`.
- [ ] **Passo 7: suite di partenza**: `docker exec php_PortAPPorta php artisan test`. Annota in
  `notes.md` (sezione «Decisioni») i test che falliscono già prima del lavoro, con il nome.

---

### Task 2: Copia del calendario nel model

Realizza [R3](overview.md#r3) e fornisce il controllo delle sovrapposizioni di [R4](overview.md#r4).

**File:**
- Modifica: `app/Models/Calendar.php`
- Test: `tests/Feature/Calendar/CalendarDuplicateTest.php` (nuovo)

**Interfacce:**
- Produce: `Calendar::duplicate(array $attributes): Calendar` — `$attributes` con chiavi `name`,
  `zone_id`, `user_type_id`, `start_date`, `stop_date`, `company_id`; restituisce il calendario nuovo
  con i `CalendarItem` già copiati.
- Produce: `Calendar::overlappingCalendars(): \Illuminate\Database\Eloquent\Collection` — i calendari
  della stessa company, zona e tipo di utenza, con almeno un `CalendarItem`, con date che si
  intersecano (`start_date <= this.stop_date` e `stop_date >= this.start_date`), escluso se stesso,
  ordinati per id.

- [ ] **Passo 1: test che falliscono**, con `DatabaseTransactions` e gli helper di
  `Tests\Feature\V2\FeatureTestV2UtilsFunctions` (`createCompany`, `createZone`, `createUserType`).
  Dati: un calendario di origine con due `CalendarItem` — uno `weekly` martedì 08:00–12:00 con due
  `TrashType`, uno `biweekly` venerdì 06:00–09:00 con `base_date` `2026-07-03` e un `TrashType`.
  - `test_duplicate_copies_every_calendar_item_with_its_trash_types`: il nuovo calendario ha i
    valori passati e `company_id` passato; ha 2 `CalendarItem` con gli stessi `day_of_week`,
    `frequency`, `start_time`, `stop_time`, `base_date` dell'origine e gli stessi id di `TrashType`
    nel pivot; gli id dei `CalendarItem` sono nuovi.
  - `test_duplicate_leaves_the_original_unchanged`: dopo la copia l'origine ha ancora 2
    `CalendarItem`, gli stessi id, gli stessi `TrashType`, e i suoi attributi non cambiano.
  - `test_duplicate_of_a_calendar_without_items_creates_an_empty_calendar` (focus 4).
  - `test_duplicate_rolls_back_when_copying_an_item_fails`: un listener
    `CalendarItem::created` che lancia `RuntimeException` al secondo `CalendarItem` creato; dopo
    l'eccezione il numero di righe di `calendars` e `calendar_items` è quello di prima. Togliere il
    listener in `tearDown` (`CalendarItem::flushEventListeners()`).
  - `test_overlapping_calendars_returns_only_same_zone_and_user_type_with_items`: con la stessa zona
    e lo stesso tipo di utenza crea un calendario sovrapposto con `CalendarItem` (atteso), uno
    sovrapposto senza `CalendarItem` (escluso), uno che termina il giorno prima dell'inizio
    (escluso); con un'altra zona, uno sovrapposto (escluso). Uno che finisce lo stesso giorno in
    cui l'altro inizia è atteso: le stagioni con un giorno in comune si sovrappongono.
- [ ] **Passo 2:** `docker exec php_PortAPPorta php artisan test tests/Feature/Calendar/CalendarDuplicateTest.php`
  → FAIL (`Call to undefined method App\Models\Calendar::duplicate()`).
- [ ] **Passo 3: implementa i due metodi** in `app/Models/Calendar.php`. `duplicate()` gira in
  `DB::transaction`: crea il calendario impostando `company_id` in modo esplicito (l'hook di
  `booted()` si registra solo se c'è un utente autenticato quando il model si avvia), poi per ogni
  `CalendarItem` dell'origine `replicate()` con il nuovo `calendar_id` e `trashTypes()->sync()` con
  gli id dell'origine.
- [ ] **Passo 4:** stesso comando del passo 2 → PASS.
- [ ] **Commit (testuale):** `feat(oc:9119): copia di un calendario con CalendarItem e TrashType`

---

### Task 3: Action «Duplica calendario»

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3--company_id-della-copia-e-canrun)

Realizza [R1](overview.md#r1), [R2](overview.md#r2), [R4](overview.md#r4), [R6](overview.md#r6),
[R7](overview.md#r7).

**File:**
- Crea: `app/Nova/Actions/CalendarDuplicateAction.php`
- Modifica: `app/Nova/Calendar.php` (`actions()`)
- Modifica: `lang/vendor/nova/it.json`
- Test: `tests/Feature/Nova/CalendarDuplicateActionTest.php` (nuovo)

**Interfacce:**
- Consuma: `Calendar::duplicate()` e `Calendar::overlappingCalendars()` (Task 2).
- Produce: `CalendarDuplicateAction::__construct(?\App\Models\Calendar $source = null)`; `uriKey()`
  di default di Nova → `calendar-duplicate-action`.

**Comportamento da fissare:**
- Registrazione in `App\Nova\Calendar::actions()`: `(new CalendarDuplicateAction($this->resource))->sole()`
  (`sole()` = inline sulla riga e nella detail view, mai su più selezionati) con
  `canSee` limitato al ruolo `company_admin`.
- `name()` → `__('Duplicate calendar')`.
- Campi, attributi in inglese: `name` (Text, `required`, `max:255`), `zone_id` (Select),
  `user_type_id` (Select), `start_date` e `stop_date` (Date, `required`; `stop_date` con
  `after_or_equal:start_date`). Default dai valori di `$source` quando c'è: all'esecuzione Nova
  istanzia le Action con un model vuoto, quindi **opzioni e regole non devono dipendere da
  `$source`**.
- Opzioni e regole di zona e tipo di utenza dallo stesso Builder, filtrato per
  `auth()->user()->admin_company_id` (trappola in `.claude/rules/nova.md`): opzioni con
  `->get()->pluck('label', 'id')` (le label di `UserType` sono traducibili), regole `Rule::in` sugli
  id. Calcolate una volta per richiesta (proprietà statica o `once()`), non una volta per riga.
- `handle()`: origine = `$models->first()`. Se `zone_id`, `user_type_id`, `start_date` e
  `stop_date` coincidono tutti con l'origine → `Action::danger(__('The copy has the same zone, user type and dates as the original: change at least one of them.'))`
  e nessuna copia ([R7](overview.md#r7)). Altrimenti `duplicate()` con
  `company_id = auth()->user()->admin_company_id`; se `overlappingCalendars()` non è vuoto →
  `Action::danger(__('Calendar #:id created, but it overlaps with: :calendars', …))` con l'elenco
  `nome (#id)` separato da virgola; se è vuoto → `Action::visit('/resources/calendars/'.$copy->id)`.
- Traduzioni in `lang/vendor/nova/it.json`: «Duplicate calendar» → «Duplica calendario», i due
  messaggi sopra in italiano (`:id` e `:calendars` restano). «name», «zone», «userType», «Start
  Date», «Stop Date» hanno già la traduzione.

- [ ] **Passo 1: test che falliscono**, chiamando le route di Nova con `actingAs($admin)`. Setup:
  `Role::findOrCreate('company_admin', 'web')`, admin con `admin_company_id` della company A, un
  calendario di origine della company A con 2 `CalendarItem`, una zona e un tipo di utenza della
  company B.
  - `test_action_is_listed_on_detail_and_on_table_row` ([R1](overview.md#r1)):
    `GET /nova-api/calendars/actions?resourceId={id}&display=detail` contiene `uriKey`
    `calendar-duplicate-action`; `GET /nova-api/calendars` ha la stessa Action fra le `actions` della
    riga.
  - `test_modal_fields_are_prefilled_and_limited_to_the_company` ([R2](overview.md#r2)): nei
    `fields` dell'Action, `name`, `zone_id`, `user_type_id`, `start_date`, `stop_date` hanno i
    valori dell'origine; le opzioni di `zone_id` e `user_type_id` non contengono gli id della company B.
  - `test_running_the_action_creates_the_copy_and_visits_it` ([R3](overview.md#r3),
    [R4](overview.md#r4)): `POST /nova-api/calendars/action?action=calendar-duplicate-action` con
    `resources={id}`, zona nuova e gli altri valori dell'origine → la risposta ha `visit.path`
    `/resources/calendars/{nuovo id}`; il nuovo calendario ha 2 `CalendarItem` e `company_id` di A.
  - `test_overlap_creates_the_copy_and_names_the_conflicts` ([R4](overview.md#r4)): nella zona di
    destinazione esiste già un calendario sovrapposto con `CalendarItem` → la copia esiste e
    `danger` contiene «si sovrappone» e `(#<id del conflitto>)`.
  - `test_identical_copy_is_blocked` ([R7](overview.md#r7)): tutti i valori uguali all'origine →
    `danger` in italiano, nessun calendario nuovo.
  - `test_other_company_calendar_is_not_duplicated` (focus 1): `resources` = calendario della
    company B → nessun calendario nuovo.
  - `test_stop_date_before_start_date_is_rejected` (focus 2): 422 su `stop_date`, nessun calendario
    nuovo.
  - `test_zone_and_user_type_of_another_company_are_rejected` (focus 3): 422 su `zone_id` e su
    `user_type_id`.
  - `test_action_name_is_italian` ([R6](overview.md#r6)): con locale `it`, il `name` restituito
    dall'endpoint delle actions è «Duplica calendario».
- [ ] **Passo 2:** `docker exec php_PortAPPorta php artisan test tests/Feature/Nova/CalendarDuplicateActionTest.php` → FAIL.
- [ ] **Passo 3: implementa** l'Action, la registrazione e le traduzioni come sopra.
- [ ] **Passo 4:** stesso comando → PASS.
- [ ] **Commit (testuale):** `feat(oc:9119): Action Nova «Duplica calendario»`

---

### Task 4: «Replicare» tolto da `Calendar`

Realizza [R5](overview.md#r5).

**File:**
- Modifica: `app/Policies/CalendarPolicy.php`
- Test: `tests/Feature/Policies/CalendarPolicyTest.php` (nuovo)

**Interfacce:**
- Produce: `CalendarPolicy::replicate(User $user, Calendar $calendar): bool` → sempre `false`.

- [ ] **Passo 1: test che falliscono:**
  - `test_calendar_cannot_be_replicated`: `$admin->can('replicate', $calendar)` è `false` e
    `(new \App\Nova\Calendar($calendar))->authorizedToReplicate($novaRequest)` è `false`.
  - `test_calendar_item_can_still_be_replicated`: con lo stesso admin,
    `(new \App\Nova\CalendarItem($item))->authorizedToReplicate($novaRequest)` è `true`.
- [ ] **Passo 2:** `docker exec php_PortAPPorta php artisan test tests/Feature/Policies/CalendarPolicyTest.php` → FAIL sul primo test.
- [ ] **Passo 3: aggiungi `replicate()`** a `CalendarPolicy`, con un commento che rimanda a
  «Duplica calendario» (oc:9119).
- [ ] **Passo 4:** stesso comando → PASS.
- [ ] **Commit (testuale):** `feat(oc:9119): niente Replicate sui calendari`

---

### Task 5: Filtro per calendario dei `CalendarItem`

Realizza [R8](overview.md#r8).

**File:**
- Modifica: `app/Nova/Filters/CalendarItemsCalendarFilter.php` (`options()`)
- Test: `tests/Feature/Nova/CalendarItemsCalendarFilterTest.php` (nuovo)

- [ ] **Passo 1: test che fallisce** —
  `test_calendars_with_the_same_name_have_distinct_options`: due calendari della company con nome
  «Marina di Pietrasanta (UD) Pietrasanta - Alta Stagione (Luglio, Agosto)» su zone diverse e uno di
  un'altra company → `options()` ha 2 voci, con valori i due id, ed etichette
  `<nome> — <label della zona> (#<id>)`; l'id dell'altra company non c'è.
- [ ] **Passo 2:** `docker exec php_PortAPPorta php artisan test tests/Feature/Nova/CalendarItemsCalendarFilterTest.php` → FAIL (1 voce invece di 2).
- [ ] **Passo 3: cambia `options()`**: stessa query per company, con `zone` caricata, ordinata per
  nome e id, chiavi = etichetta sopra, valori = id.
- [ ] **Passo 4:** stesso comando → PASS; poi la suite intera, confrontata con quella del Task 1
  passo 7.
- [ ] **Commit (testuale):** `fix(oc:9119): filtro CalendarItem distingue i calendari omonimi`

---

### Task 6: Prova a mano nel Nova locale

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-6--nova-locale-servito-con-php-artisan-serve)

Verifica a mano di [R1](overview.md#r1), [R2](overview.md#r2), [R4](overview.md#r4),
[R7](overview.md#r7) sul modal reso da Nova, con i dati copiati dalla produzione.

- [ ] **Passo 1:** `docker exec php_PortAPPorta php artisan optimize:clear`, poi Nova su
  `http://127.0.0.1:8800`, entrando come un utente `company_admin` di ERSU (company 1).
- [ ] **Passo 2:** sul calendario 554 «Duplica calendario» dalla detail view: i cinque campi sono
  precompilati, la select delle zone ha solo zone ERSU. Conferma senza cambiare nulla → messaggio
  di [R7](overview.md#r7), nessun calendario nuovo.
- [ ] **Passo 3:** zona «Pietrasanta - Utenza balneare» (97) e nome nuovo → si apre la detail view
  del calendario nuovo con 7 `CalendarItem`, come il 554. Se in zona 97 c'è già un calendario UD
  sovrapposto, compare invece il messaggio con il conflitto.
- [ ] **Passo 4:** l'Action c'è anche dal menu della riga nell'index; «Replicare» non c'è più su
  `Calendar` e c'è ancora su `CalendarItem`; il filtro dei `CalendarItem` mostra tre opzioni
  distinte per i tre calendari con il nome del 554.
- [ ] **Passo 5:** annota in `notes.md` chi ha provato, quando e cosa: diventa la riga `Verifica` a
  mano dei requisiti alla chiusura.

---

### Task 7: Guida per i gestori

> ⚠️ Non fatto: [notes.md](notes.md#2026-12-10--guida-per-i-gestori-non-ancora-aggiornata)

Realizza [R9](overview.md#r9). Si fa dopo il merge in produzione e **prima** della risposta al
cliente.

- [ ] **Passo 1:** scrivi la sezione «Duplicare un calendario» per la guida
  (`docs.google.com/document/d/1Mnfq-cLNA01itQR_soZzOKmjRc8B1Pn5xQUb-n3JxD0`): dove si trova
  l'Action, i cinque campi, il blocco della copia identica, il messaggio sulle sovrapposizioni, il
  fatto che «Replicare» non c'è più. Nessun nome di file o classe.
- [ ] **Passo 2:** il dev approva il testo; si inserisce nel Google Doc (dal connettore, se il
  documento lo permette, altrimenti lo inserisce il dev).
- [ ] **Passo 3:** annota in `notes.md` chi l'ha aggiornata e quando.
