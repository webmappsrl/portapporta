> Ticket: oc:9136
> Overview approvata il 2026-12-22 · impronta `d42a0e0dff351cb3e5d4a25822478326add25006`

# Notes — Filtro "tipo di rifiuto" in Calendar Items

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

### Task 1 — Resa HTML dei tipi di rifiuto
2026-12-22, dal controllo a mano (vedi «Bug trovati»). Il piano prevedeva un pallino `display:inline-block` con bordo `rgba(0,0,0,.25)`. Il pallino è diventato `flex:0 0 10px` con `box-sizing:border-box`, allineato alla prima riga del nome (`align-items:flex-start`, `margin-top:0.4em`), e il bordo `rgba(128,128,128,.5)`: con il nome su due righe il flex restringeva il pallino in un ovale, e il bordo nero non si vedeva in dark mode.

### Task 2 — Field su index, detail view e form
2026-12-22. Il `Heading` del form non mostra il valore risolto ma il suo meta `value`, che `Heading::__construct` imposta al nome del Field (`vendor/laravel/nova/src/Fields/Heading.php:31`): `resolveUsing` non avrebbe avuto effetto. L'HTML si passa quindi con `withMeta(['value' => …])`. Due aggiunte rispetto al piano:
- il `Heading` non ha l'etichetta a sinistra come gli altri Field, quindi l'HTML comincia con il titolo «Tipi di rifiuto»;
- `hideWhenCreating()`: in creazione l'item non ha ancora TrashType (si collegano dopo, dal `BelongsToMany`), e il form mostrerebbe solo `—`.
- **Scartato:** un Field custom Vue che mostri HTML nel form, troppo costoso per un dato in sola lettura.

### Task 3 — Filtro `CalendarItemsTrashTypeFilter`
2026-12-22, deciso dal dev durante il controllo a mano. Il piano metteva `(#<id>)` in tutte le etichette; nel menu del filtro, per il gestore, era solo rumore (gli id non li conosce e ERSU non ha nomi doppi). L'id ora compare solo quando nella company ci sono due TrashType con lo stesso nome tradotto: [R4](overview.md#r4) resta rispettato, e il test sugli omonimi controlla le due etichette con l'id.
- **Scartato:** id sempre, come in `CalendarItemsCalendarFilter`: lì i calendari omonimi sono frequenti (ogni copia nasce con il nome dell'originale), qui no.

## Bug trovati

### 2026-12-22 — Pallino ovale quando il nome va a capo
- Nel controllo a mano dell'index (dark mode), con nomi su due righe come «Rifiuto urbano residuo (RuR)» il pallino diventava un ovale stretto e poco visibile: il contenitore `inline-flex` restringeva lo `<span>` del pallino.
- Corretto con `flex:0 0 10px` e `box-sizing:border-box`; il pallino è allineato alla prima riga del nome (`align-items:flex-start`, `margin-top:0.4em`). Il bordo passa da `rgba(0,0,0,.25)`, invisibile sullo sfondo scuro, a `rgba(128,128,128,.5)`. Il test controlla che ogni pallino abbia `flex:0 0 10px`.

## Decisioni

### 2026-12-22 — Tag `portapporta` associato al ticket
- Associato il tag Orchestrator `portapporta` (id 607), caratteristica: repository. Scartati `Backend Cyclando` e due tag `Documentation: …`, che riguardano altri progetti o altri temi.
- Tag di contenuto (`calendari`) saltati su scelta del dev.

### 2026-12-22 — Overview in review prima del piano
- L'overview è stata committata da sola (`b923131`) e rivista da Alessandro Peci sulla PR draft #64, approvata senza commenti. Il commit di riferimento della versione approvata è quindi `b923131`, non il primo commit con il codice.
- **Scartato:** il primo commit con codice, piano e note insieme, come prevede il workflow: il dev ha voluto la review dell'overview prima di cominciare.

### 2026-12-22 — Esito della review formale
- `wm-review-ticket`: approvato con riserve, nessun bloccante. Applicati i cleanup che lasciavano un requisito senza prova: test sul filtro registrato nella Resource, sulla combinazione con il filtro per calendario e con la restrizione alla company ([R5](overview.md#r5)), sul `Heading` del form ([R3](overview.md#r3)); divergenza del Task 1; numeri ERSU; righe `Verifica` di [R1](overview.md#r1).
- **Scartato:** costruire il meta del `Heading` solo nelle richieste di modifica: misurato in locale, `trashTypesBadgesHtml()` su 20 item del calendario 742 costa 0,344 ms in tutto, quindi il calcolo in più su index e `HasMany` vale meno di mezzo millisecondo per pagina.
- **Scartato:** factory con nomi diversi in `it` e `en` per dimostrare la lingua: `name` è risolto da spatie translatable sul locale dell'app; in tinker il TrashType 14 (`{"it":"Pannoloni","en":"Diapers"}`) restituisce «Pannoloni» con locale `it`.
- **Scartato:** commit `test(oc:9136)` separati come nel piano: la PR si mergia in squash e diventa un commit solo.

### 2026-12-22 — Permesso `manage_calendars` creato nei test
- `CalendarItemPolicy::viewAny` richiede `manage_calendars`, che nel repo non viene creato da nessuna migration o seeder: esiste solo nei dati. I test HTTP lo creano con `Permission::findOrCreate` e lo danno al company admin.

## Follow-up

- `CLAUDE.md` non aggiornato su richiesta del dev (2026-12-22): l'aggiornamento lo fa Alessandro Peci, se serve. Mancano la riga nell'indice `## Conoscenza` per `docs/knowledge/9136-filtro-tipo-di-rifiuto-in-calendar-items.md` e, in `## Trappole`, la voce `nova.md` che non nomina le trappole nuove (HTML nel form, Heading, wrapping).
- `CLAUDE.md`, tabella Comandi: il container locale si chiama `php_portapporta`, non `php_PortAPPorta`. **⚠️ Superato (2026-12-22):** non è un errore. `compose.yml` usa `container_name: "php_${APP_NAME}"`, quindi il nome dipende dal `.env` di ciascuno, e `CLAUDE.md` lo dice già («nomi container da `APP_NAME` in `.env`»).
- `App\Models\CalendarItem::$fillable` contiene `trash_type_id`, colonna che in `calendar_items` non esiste più.
- `CalendarItemsCalendarFilter::apply()` passa il valore del filtro a `where('calendar_id', …)` senza controllarlo: un valore non numerico nell'URL dà un errore Postgres.
- `app/Nova/CalendarItem.php` ha quattro `use` non usati già su `develop`: `App\Models\Company`, `Illuminate\Http\Request`, `NovaAttachMany\AttachMany`, `Laravel\Nova\Fields\FormData`.
- L'attach del `BelongsToMany` dei tipi di rifiuto non limita esplicitamente i tipi alla company (`relatableQuery`).
