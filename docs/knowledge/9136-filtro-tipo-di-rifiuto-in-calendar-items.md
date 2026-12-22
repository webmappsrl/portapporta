# Tipi di rifiuto nei Calendar Items di Nova: colonna e filtro

## Come funziona oggi
- La Resource `App\Nova\CalendarItem` mostra i TrashType di ogni item con la stessa resa su index (anche nella relazione `HasMany` della detail view di Calendar), detail view e form di modifica: un pallino del colore con bordo grigio e il nome, in linea con a capo. L'HTML lo produce `CalendarItem::trashTypesBadgesHtml()`, con soli stili inline.
- Il pallino compare solo se `TrashType.color` è `#rrggbb` (maiuscole o minuscole); senza colore valido resta il nome. Un item senza TrashType mostra `—`. Il nome passa sempre da `e()`.
- Il colore si imposta sul TrashType (Field `Color`): nel DB locale, a dicembre 2026, ERSU ne aveva 10 su 20 senza colore.
- Nel form la stessa resa passa da un `Heading`, nascosto in creazione; sull'index il Text va a capo. I dettagli di Nova che lo impongono sono in `.claude/rules/nova.md`.
- `CalendarItemsTrashTypeFilter` filtra per TrashType con `whereHas`, più l'opzione «Nessun tipo di rifiuto» (`'none'`, `doesntHave`). Le opzioni sono i TrashType di `admin_company_id`; l'id compare nell'etichetta solo per i nomi doppi. Valori non numerici lasciano la query invariata.
- `$with = ['trashTypes']` è sulla Resource, non sul model: l'API V2 serializza `CalendarItem` e il suo test confronta i ritiri senza `->etc()`.
- Esisteva già, e resta, la ricerca per nome del TrashType (`SearchableRelation('trashTypes', 'name')`).

## Perché così
- **Colonna e filtro insieme** (oc:9136): il gestore ERSU ricontrolla i calendari a ogni cambio di stagione e doveva aprire ogni item per vedere il rifiuto; aveva cercato il dato fra i filtri.
- **Pallino + nome, non etichetta colorata** (oc:9136): con colori scelti liberamente (`#f7ea51`, `#ffffff`) un testo su sfondo colorato non si legge; il nome resta indispensabile perché più tipi condividono lo stesso colore (`#ff0000` su 8 tipi nel DB locale).
- **Stessa resa ovunque, form compreso** (oc:9136): lo stesso dato si mostra con lo stesso elemento; il vecchio Field del form stampava i nomi senza escape.
- **«Nessun tipo di rifiuto»** (oc:9136): serve a trovare item incompleti; nel DB locale ERSU non ne aveva, le altre company sì (19).
- **Resa nel model** (oc:9136): un metodo si testa da solo, mentre le closure dei Field si testano solo via `/nova-api`; evita anche una terza copia della closure.

## Come ci siamo arrivati
- **Id sempre nell'etichetta del filtro** (oc:9136, superata): come in `CalendarItemsCalendarFilter`; per il gestore era rumore, e i TrashType omonimi sono rari, a differenza dei calendari copiati.
- **Text `asHtml` anche nel form** (oc:9136, superata): nel form Nova non mostra HTML in un Text (vedi `.claude/rules/nova.md`).
- **`ND` per gli item senza TrashType** (oc:9136, superata): detail view e form scrivevano `ND`; ora `—`, lo stesso segno che Nova usa per un valore vuoto.
- **Meta del `Heading` solo nelle richieste di modifica** (oc:9136, scartata): calcolarlo su ogni riga costa 0,344 ms per 20 item, misurato in locale: il risparmio sarebbe trascurabile.
