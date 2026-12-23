> Ticket: oc:9136
> Stato: chiusa il 2026-12-22 · approvata il 2026-12-22

# Filtro "tipo di rifiuto" in Calendar Items

## Cosa cambia

Nell'index Nova dei Calendar Items compare una colonna con i tipi di rifiuto di ogni item, ciascuno con un pallino del suo colore accanto al nome. La stessa resa sostituisce l'elenco dei tipi di rifiuto nella detail view e il testo in sola lettura del form. Sopra l'index c'è un filtro nuovo per tipo di rifiuto, che ha anche l'opzione «Nessun tipo di rifiuto» per trovare gli item vuoti.

## Perché

Il gestore ERSU aggiorna i calendari a ogni cambio di stagione. Prima di questo lavoro, per sapere quale rifiuto si raccoglie in un giorno, doveva aprire la detail view di ogni Calendar Item: l'index mostra solo ID, Calendar, Day of Week, Frequency, Start Hour e Stop Hour. Ha cercato fra i filtri un modo per arrivarci e non l'ha trovato (customer_request del 2026-12-14).

## Punto di partenza

- `App\Nova\CalendarItem` (`app/Nova/CalendarItem.php`) ha tre Field per i tipi di rifiuto:
  - un Text `asHtml()->onlyOnDetail()`, che crea un `<ul>` con i nomi stampati senza escape;
  - un Text `asHtml()->onlyOnForms()->readonly()`, con i nomi uno dopo l'altro senza escape;
  - il `BelongsToMany` `TrashTypes`, da cui si aggiungono e si tolgono i tipi.

  Oggi nessuno dei tre compare sull'index. La Resource ha però già una ricerca per nome del tipo di rifiuto: `searchableColumns()` contiene `SearchableRelation('trashTypes', 'name')`.
- La relazione `CalendarItem::trashTypes()` è un `belongsToMany` verso `TrashType`, con la pivot `calendar_item_trash_type`: un item può avere più tipi di rifiuto. Nel DB locale 1.101 item hanno 1 tipo, 490 ne hanno 2, 222 ne hanno 3, 59 ne hanno 4 e 19 non ne hanno nessuno.
- `TrashType` ha `company_id`, `color` (varchar nullable, `#rrggbb`, valorizzato su 50 tipi su 67 nel DB locale, e su 9 dei 20 tipi di ERSU) e `name`, tradotto con spatie translatable.
- L'unico filtro della Resource è `CalendarItemsCalendarFilter`, che filtra per calendario e prende le opzioni da `admin_company_id`. `WasteTrashTypeFilter` filtra la colonna `trash_type_id` delle Waste e non limita le opzioni alla company: non si può riusare.
- La Resource non dichiara `$with`, e `indexQuery` limita gli item ai calendari della company del gestore.
- I Calendar Items si aprono dalla voce di menu e dalla relazione `HasMany` nella detail view di Calendar (20 per pagina).

## Requisiti

- <a id="r1"></a>**R1** — L'index dei Calendar Items, sia dalla voce di menu sia dalla relazione `HasMany` nella detail view di Calendar, mostra una colonna «Tipi di rifiuto». Per ogni tipo di rifiuto dell'item ci sono un pallino del colore del tipo, con un bordo sottile che lo rende visibile su sfondo chiaro e scuro, e il nome nella lingua dell'applicazione, sottoposto a escape. I tipi stanno in linea e vanno a capo quando la colonna è piena.
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_each_trash_type_has_a_bordered_dot_with_its_color_and_its_name`
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_the_index_shows_the_trash_types_column`
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_the_calendar_detail_has_many_shows_the_trash_types_column`
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_the_trash_type_name_is_escaped`
  - Verifica: a mano — Carla Cupani, 2026-12-22: index dalla voce di menu e relazione `HasMany` del calendario 742 in locale (ERSU), light e dark mode; pallini rotondi anche con «Rifiuto urbano residuo (RuR)» su due righe, `#000000` (Altro) visibile in dark mode
- <a id="r2"></a>**R2** — Il colore vale solo se ha la forma `#rrggbb`, con lettere maiuscole o minuscole. Un tipo di rifiuto senza colore, o con un colore che non ha quella forma, mostra solo il nome, senza pallino. Un item senza tipi di rifiuto mostra `—`.
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_a_trash_type_without_a_valid_color_shows_only_its_name`
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_an_item_without_trash_types_shows_a_dash`
- <a id="r3"></a>**R3** — La detail view e il form di un Calendar Item mostrano i tipi di rifiuto con la stessa resa di [R1](#r1) e [R2](#r2): pallino con bordo e nome, in linea, `—` se l'item non ha tipi. Nel form la resa è in sola lettura e non viene salvata. Prende il posto dell'elenco `<ul>` della detail view e del Field in sola lettura del form. Il `BelongsToMany` resta com'è.
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_the_edit_form_shows_the_trash_types_as_html_and_the_create_form_does_not`
  - Verifica: a mano — Carla Cupani, 2026-12-22: detail view e form di modifica di un item in locale (ERSU)
- <a id="r4"></a>**R4** — L'index dei Calendar Items ha un filtro per tipo di rifiuto. Le opzioni sono solo i tipi di rifiuto della company del gestore, più l'opzione «Nessun tipo di rifiuto». Due tipi di rifiuto diversi sono sempre due opzioni diverse, anche se hanno lo stesso nome.
  - Verifica: [CalendarItemsTrashTypeFilterTest.php](../../../tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php) › `test_options_are_the_company_trash_types_plus_no_trash_type`
  - Verifica: [CalendarItemsTrashTypeFilterTest.php](../../../tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php) › `test_trash_types_with_the_same_name_have_distinct_options`
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_the_index_offers_the_trash_type_filter`
- <a id="r5"></a>**R5** — Scegliendo un tipo di rifiuto, l'index mostra gli item che lo hanno, anche insieme ad altri tipi. Scegliendo «Nessun tipo di rifiuto», mostra solo gli item senza tipi. Il filtro si combina con il filtro per calendario e non mostra mai item di calendari di altre company.
  - Verifica: [CalendarItemsTrashTypeFilterTest.php](../../../tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php) › `test_a_trash_type_selects_the_items_that_have_it_also_with_other_types`
  - Verifica: [CalendarItemsTrashTypeFilterTest.php](../../../tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php) › `test_no_trash_type_selects_only_the_items_without_types`
  - Verifica: [CalendarItemResourceTest.php](../../../tests/Feature/Nova/CalendarItemResourceTest.php) › `test_the_trash_type_filter_combines_with_the_calendar_filter_and_never_shows_other_companies`
- <a id="r6"></a>**R6** — Le stringhe nuove hanno il testo base in inglese e la traduzione italiana in `lang/vendor/nova/it.json`.
  - Verifica: [it.json](../../../lang/vendor/nova/it.json) › `by trash type`

## Rischi

Tutti i rischi emersi in challenge e in review sono stati mitigati nel codice e coperti da test o dal controllo a mano. Resta aperto uno solo:
- **Colore mancante per ERSU:** nel DB locale 10 dei 20 tipi di rifiuto di ERSU non hanno colore e appaiono senza pallino (erano 11: durante il controllo a mano a «Pannoloni» è stato dato `#ffffff`). Un colore bianco si vede solo grazie al bordo grigio del pallino. Va detto nella risposta al cliente sul ticket oc:9136: il colore si imposta sul tipo di rifiuto.

## Out of scope

- La traduzione delle opzioni `weekly` / `biweekly` del Field Frequency, che non sono tradotte.
- Il `BelongsToMany` dei tipi di rifiuto, e in particolare quali tipi propone l'attach: nel DB locale nessun item è legato a un tipo di un'altra company, ma `relatableQuery` non lo impedisce in modo esplicito.
- L'ordinamento dell'index per tipo di rifiuto.

## Moduli toccati

Tutti nel repo `portapporta`:
- `app/Models/CalendarItem.php`
- `app/Nova/CalendarItem.php`
- `app/Nova/Filters/CalendarItemsTrashTypeFilter.php` (nuovo)
- `lang/vendor/nova/it.json`
- `tests/Feature/Nova/CalendarItemResourceTest.php` (nuovo)
- `tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php` (nuovo)
- `docs/features/9136-filtro-tipo-di-rifiuto-in-calendar-items/` (overview, piano, note)
