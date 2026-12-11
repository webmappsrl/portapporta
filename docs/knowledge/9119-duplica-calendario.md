# Copia di un calendario: «Duplica calendario»

## Come funziona oggi
- Action Nova `CalendarDuplicateAction` sulla Resource `Calendar`, nella detail view e nella riga dell'index, un calendario per volta (`sole()`). Il modal è precompilato con nome, zona, tipo di utenza e date dell'originale; alla conferma l'utente arriva sulla detail view della copia.
- `Calendar::duplicate()` copia in transazione il calendario, i suoi `CalendarItem` e il pivot `TrashType` (`CalendarItem::replicateWithTrashTypes()`, usato anche da `CalendarItemAdvancedReplicateAction`). La copia tiene la `company_id` dell'originale.
- La copia non nasce se zona, tipo di utenza, data di inizio e data di fine sono uguali a quelli dell'originale o di un altro calendario della company con `CalendarItem` (`calendarsWithSameZoneUserTypeAndDates()`).
- Se la copia si sovrappone ad altri calendari con `CalendarItem` della stessa zona e tipo di utenza (`overlappingCalendars()`, date estreme incluse), nasce lo stesso e l'utente vede un avviso che li nomina. Se l'originale non ha `CalendarItem`, l'avviso dice che la copia è vuota.
- «Replicare» di Nova è spento sui calendari di tutte le company (`CalendarPolicy::replicate()` restituisce `false`): creava un calendario senza `CalendarItem`. Sui `CalendarItem` resta.
- Nel form di `Calendar` la data di fine non può precedere quella di inizio (`after_or_equal:start_date`).

## Perché così
- **Copia con i ritiri** (oc:9119): un calendario nuovo nasce vuoto e i ritiri andavano reinseriti a mano, giorno per giorno e materiale per materiale.
- **Sovrapposizioni consentite, copie identiche no** (oc:9119): una stagione può legittimamente toccare quella vicina; una copia con zona, utenza e date uguali è solo un doppione.

## Rischi aperti
- **Peso dell'index dei calendari** (oc:9119): i campi dell'Action, con le opzioni di zona e tipo di utenza, si serializzano in ogni riga. Misura sul database locale, company ERSU: 25 righe pesano 315 KB, contro circa 142 KB senza l'Action. Se pesa nell'uso reale, l'Action si lascia solo nella detail view.
- **Comandi di sync Ersu, Asmiu e Rea** (`app/Console/Commands/{Ersu,Asmiu,Rea}InstanceJsonSyncCommand.php`): cercano il calendario con `updateOrCreate` per nome e date, senza zona; rilanciati a mano dopo una copia che tiene nome e date potrebbero riscriverla. Non sono nello scheduler.
