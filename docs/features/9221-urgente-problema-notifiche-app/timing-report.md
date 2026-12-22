> Ticket: oc:9221

# Rapporto sui tempi della selezione dei destinatari

Misure in sola lettura sul database di produzione (`php-prod-pap`), 22/12/2026 alle 10:06 (ora
italiana), server scarico (load average 0,00 prima della misura, 4 CPU). Nessuna scrittura,
nessun invio. Script: `timing-baseline.php` (fuori dal repo).

## Logica attuale (prima delle modifiche)

| Notifica | Utenti ERSU con token | Query eseguite | Tempo totale | Tempo medio per query | Destinatari |
|---|---|---|---|---|---|
| #311 (1 zona) | 17.861 | 17.862 | **45,46 s** | 2,29 ms | 504 utenti |

`EXPLAIN ANALYZE` della query per utente (`select * from addresses where user_id = ? limit 1`):
`Seq Scan on addresses`, 29.203 righe scartate per trovarne una, 4,05 ms. Su `addresses` non c'è
nessun indice su `user_id`.

Timeout del job in Horizon: 60 s. Da sola e a server scarico, la selezione usa già tre quarti
del tempo a disposizione. Il 21/12, con 8 notifiche in parallelo, nessuna è rientrata nei 60 s
tranne l'ultima, quando le altre erano già state interrotte (58 s).

## Query nuova (una sola query, ancora senza indice)

`EXPLAIN ANALYZE`: `Hash Semi Join` fra `users` e `addresses`, una scansione per tabella.

| Notifica | Zone | Tempo |
|---|---|---|
| #311 | 1 | 24,9 ms |
| #307 (tutte le 23 zone, 13.559 token) | 23 | 49,8 ms |

Le 29 notifiche ERSU in coda, una alla volta:

| Orario | Notifiche | Token per notifica | Tempo massimo |
|---|---|---|---|
| 22/12 18:00 | #311–317 | 48 – 582 | 0,035 s |
| 24/12 15:00 | #323, 324, 327, 331, 335, 339, 345 | 187 – 5.064 | 0,077 s |
| 28/12 18:00 | #310, 320, 321, 329, 332, 337, 340, 343 | 187 – 5.064 | 0,051 s |
| 31/12 15:00/18:00 | #322, 325, 328, 333, 336, 341, 344 | 187 – 5.064 | 0,047 s |
| 07/12/2027 18:00 | #303 | 1.403 | 0,043 s |

Le 8 notifiche del 28/12 alle 18:00 eseguite **in parallelo** (8 processi insieme): tempo per
notifica fra 0,010 e 0,048 s, tutte concluse in 0,58 s compreso l'avvio dei processi.

La differenza fra 504 utenti (logica attuale) e 503 token (query nuova) per la #311 viene dai
token FCM uguali su utenti diversi, che la query nuova conta una volta sola.

## Dopo il deploy

Stesse misure, 22/12/2026 alle 11:10 (ora italiana), dopo il deploy di `6a46213` con l'indice
`addresses_user_id_index` presente.

| Misura | Prima | Dopo |
|---|---|---|
| Logica vecchia, #311 (17.862 query) | 45,46 s (2,29 ms a query) | 15,16 s (0,64 ms a query) |
| Query per utente (`EXPLAIN ANALYZE`) | `Seq Scan`, 4,05 ms | `Index Scan using addresses_user_id_index`, 0,047 ms |
| Query nuova, #307 (23 zone) | 49,8 ms | 50,1 ms |
| Query nuova, 7 notifiche del 22/12 alle 18:00 | 0,006 – 0,035 s | 0,007 – 0,033 s |
| 8 notifiche del 28/12 in parallelo | 0,010 – 0,048 s, 0,58 s in tutto | 0,010 – 0,050 s, 0,64 s in tutto |

L'indice serve soprattutto alla logica vecchia e a ogni lettura degli indirizzi di un utente: la
query nuova legge comunque tutti gli indirizzi delle zone con un `Hash Semi Join`, e il suo tempo
non cambia. Con la sola logica vecchia e l'indice, una notifica ERSU starebbe comunque a 15 s,
un quarto del timeout: la query unica è quella che toglie il problema.
