> Ticket: oc:9136
> Overview approvata il 2026-12-22 · impronta `d42a0e0dff351cb3e5d4a25822478326add25006`

# Notes — Filtro "tipo di rifiuto" in Calendar Items

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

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

### 2026-12-22 — Permesso `manage_calendars` creato nei test
- `CalendarItemPolicy::viewAny` richiede `manage_calendars`, che nel repo non viene creato da nessuna migration o seeder: esiste solo nei dati. I test HTTP lo creano con `Permission::findOrCreate` e lo danno al company admin.

## Follow-up

- `CLAUDE.md`, tabella Comandi: il container locale si chiama `php_portapporta`, non `php_PortAPPorta`.
- `App\Models\CalendarItem::$fillable` contiene `trash_type_id`, colonna che in `calendar_items` non esiste più.
- `CalendarItemsCalendarFilter::apply()` passa il valore del filtro a `where('calendar_id', …)` senza controllarlo: un valore non numerico nell'URL dà un errore Postgres.
- L'attach del `BelongsToMany` dei tipi di rifiuto non limita esplicitamente i tipi alla company (`relatableQuery`).
