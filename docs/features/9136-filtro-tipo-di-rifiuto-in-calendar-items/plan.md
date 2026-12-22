> Ticket: oc:9136
> Stato: seguito, con 3 divergenze annotate in notes.md

# Piano — Filtro "tipo di rifiuto" in Calendar Items

Branch: `feature/oc-9136-filtro-tipo-di-rifiuto-in-calendar-items`. Tutto nel repo `portapporta`. Nessun commit durante l'esecuzione. Commit previsti: `feat(oc:9136): …` per il codice, `test(oc:9136): …` per i test.

## Task 1 — Resa HTML dei tipi di rifiuto ([R1](overview.md#r1), [R2](overview.md#r2), [R3](overview.md#r3))
> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1--resa-html-dei-tipi-di-rifiuto)

- Aggiungere in `App\Models\CalendarItem` il metodo `trashTypesBadgesHtml(): string`, che produce l'HTML della colonna. Se la relazione `trashTypes` è già caricata la usa senza nuove query.
- Per ogni tipo: `<span>` con pallino (`display:inline-block`, 10px, `border-radius:50%`, `border:1px solid rgba(0,0,0,.25)`) e il nome passato a `e()`.
- Pallino solo se il colore passa `/^#[0-9a-f]{6}$/i`; altrimenti solo il nome. Nome mancante → stringa vuota.
- Contenitore `display:flex; flex-wrap:wrap; gap`, con soli stili inline (le classi Tailwind potrebbero mancare dal CSS di Nova). Nessun tipo → `—`.

## Task 2 — Field su index, detail view e form ([R1](overview.md#r1), [R3](overview.md#r3))
> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-2--field-su-index-detail-view-e-form)

- In `App\Nova\CalendarItem::fields()` togliere i due Text di oggi (`onlyOnDetail` e `onlyOnForms()->readonly()`).
- Aggiungere `Text::make(__('Trash Types'), …)->asHtml()->exceptOnForms()` alimentato da `trashTypesBadgesHtml()`, con `wrapping = true` (via `tap`) perché le celle Nova non vadano a capo con `whitespace-nowrap`.
- Nel form: `Heading::make(…)->asHtml()->onlyOnForms()`, con la stessa funzione: Heading è l'unico Field di form che mostra HTML ed è fuori da fill e validazione.
- Aggiungere `public static $with = ['trashTypes'];` sulla Resource, non sul model, per non toccare l'API V2 (trappola `verifyCalendarItemSchedule`).

## Task 3 — Filtro `CalendarItemsTrashTypeFilter` ([R4](overview.md#r4), [R5](overview.md#r5))
> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3--filtro-calendaritemstrashtypefilter)

- Nuovo `app/Nova/Filters/CalendarItemsTrashTypeFilter.php` sul modello di `CalendarItemsCalendarFilter`, con nome `__('by trash type')`.
- `options()`: `TrashType` con `company_id = admin_company_id`, ordinati in PHP sul nome tradotto, etichetta `"<nome> (#<id>)"` perché gli omonimi restino distinti; in fondo `__('No trash type') => 'none'`.
- `apply()`: `'none'` → `doesntHave('trashTypes')`; valore numerico → `whereHas('trashTypes', fn ($q) => $q->whereKey((int) $value))`; altri valori → query invariata.
- Registrarlo in `filters()` accanto a `CalendarItemsCalendarFilter`.

## Task 4 — Traduzioni ([R6](overview.md#r6))
- In `lang/vendor/nova/it.json`: «by trash type» → «per tipo di rifiuto», «No trash type» → «Nessun tipo di rifiuto». Per il titolo della colonna si riusa `Trash Types`.

## Task 5 — Test
- `tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php`: opzioni solo della company dell'admin, omonimi distinti, voce `none`; `apply` con un tipo (anche insieme ad altri), con `none` e con un valore non numerico.
- `tests/Feature/Nova/CalendarItemResourceTest.php`: `trashTypesBadgesHtml` con colore minuscolo, `#754D17`, `null`, fuori forma, nome con `<b>` passato a escape, item senza tipi.
- Due richieste HTTP con `createCompanyAdmin`: `/nova-api/calendar-items` e la stessa con `viaResource=calendars&viaResourceId=…&viaRelationship=CalendarItems`, entrambe 200 e con la colonna nelle righe.
- Factory con `company_id` e `color` espliciti; `__()` nelle asserzioni sulle etichette.
- Eseguire: `docker exec php_portapporta php artisan test` sul DB `pap_test`.

## Task 6 — Controllo a mano in locale
- Index dalla voce di menu, `HasMany` nella detail view di Calendar, detail view e form di un item, in light e dark mode, con `#000000` e `#f2efef`.
