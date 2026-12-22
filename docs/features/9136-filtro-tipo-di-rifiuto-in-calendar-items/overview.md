> Ticket: oc:9136
> Stato: approvata il 2026-12-22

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
- <a id="r2"></a>**R2** — Il colore vale solo se ha la forma `#rrggbb`, con lettere maiuscole o minuscole. Un tipo di rifiuto senza colore, o con un colore che non ha quella forma, mostra solo il nome, senza pallino. Un item senza tipi di rifiuto mostra `—`.
- <a id="r3"></a>**R3** — La detail view e il form di un Calendar Item mostrano i tipi di rifiuto con la stessa resa di [R1](#r1) e [R2](#r2): pallino con bordo e nome, in linea, `—` se l'item non ha tipi. Nel form la resa è in sola lettura e non viene salvata. Prende il posto dell'elenco `<ul>` della detail view e del Field in sola lettura del form. Il `BelongsToMany` resta com'è.
- <a id="r4"></a>**R4** — L'index dei Calendar Items ha un filtro per tipo di rifiuto. Le opzioni sono solo i tipi di rifiuto della company del gestore, più l'opzione «Nessun tipo di rifiuto». Due tipi di rifiuto diversi sono sempre due opzioni diverse, anche se hanno lo stesso nome.
- <a id="r5"></a>**R5** — Scegliendo un tipo di rifiuto, l'index mostra gli item che lo hanno, anche insieme ad altri tipi. Scegliendo «Nessun tipo di rifiuto», mostra solo gli item senza tipi. Il filtro si combina con il filtro per calendario e non mostra mai item di calendari di altre company.
- <a id="r6"></a>**R6** — Le stringhe nuove hanno il testo base in inglese e la traduzione italiana in `lang/vendor/nova/it.json`.

## Rischi

- **N+1 sull'index:** la colonna legge `trashTypes` per ogni riga. Mitigazione: eager load della relazione sulla Resource.
- **Opzioni del filtro di un'altra company:** è il difetto di `WasteTrashTypeFilter`. Mitigazione: le opzioni si prendono da `admin_company_id`, come in `CalendarItemsCalendarFilter`, e c'è un test dedicato.
- **HTML nel nome del tipo di rifiuto:** il Field è `asHtml`. Mitigazione: escape del nome e controllo del colore ([R2](#r2)) prima di metterlo nello `style`.
- **Un errore nel Field blocca due schermate:** la relazione `HasMany` nella detail view di Calendar usa gli stessi Field della Resource, quindi un'eccezione nella closure rompe sia l'index dei Calendar Items sia la detail view di ogni Calendar. Mitigazione: il Field non presume nulla (nome mancante, colore assente, nessun tipo), e i test chiamano `/nova-api/calendar-items` con e senza `viaResource=calendars`.
- **Pallini poco visibili:** nel DB locale ci sono `#000000`, `#f2efef`, `#ccc7c7` e `#f7f26c`, e `#ff0000` è usato da 8 tipi. Mitigazione: bordo intorno al pallino ([R1](#r1)); il nome resta sempre accanto al colore.
- **Colore maiuscolo:** nel DB locale c'è `#754D17`. Mitigazione: controllo che ignora maiuscole e minuscole ([R2](#r2)).
- **Il form di Nova non mostra HTML in un Field Text:** il componente Text del form mette il valore in un `<input>` e ignora `asHtml` (`vendor/laravel/nova/resources/js/fields/Form/TextField.vue`). Fra i Field di form solo `Heading` lo rispetta. Mitigazione: nel form la resa di [R3](#r3) si ottiene con un Field che mostra HTML, alimentato dalla stessa funzione della colonna.
- **Cambio visibile nella detail view:** un item senza tipi passa da `ND` a `—`.
- **Colore mancante per ERSU:** nel DB locale solo 9 dei 20 tipi di rifiuto di ERSU hanno un colore, quindi più di metà apparirà senza pallino. Mitigazione: la risposta al cliente dice che il colore si imposta sul tipo di rifiuto.

## Out of scope

- La traduzione delle opzioni `weekly` / `biweekly` del Field Frequency, che non sono tradotte.
- Il `BelongsToMany` dei tipi di rifiuto, e in particolare quali tipi propone l'attach: nel DB locale nessun item è legato a un tipo di un'altra company, ma `relatableQuery` non lo impedisce in modo esplicito.
- L'ordinamento dell'index per tipo di rifiuto.

## Moduli toccati

Previsti, tutti nel repo `portapporta`:
- `app/Nova/CalendarItem.php`
- `app/Nova/Filters/CalendarItemsTrashTypeFilter.php` (nuovo)
- `lang/vendor/nova/it.json`
- `tests/Feature/Nova/CalendarItemsTrashTypeFilterTest.php` (nuovo)
- `tests/Feature/Nova/CalendarItemResourceTest.php` (nuovo)
