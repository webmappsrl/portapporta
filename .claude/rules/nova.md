---
paths:
  - "app/Nova/**"
---

# Trappole: Nova

- Per il fallback company di un company_admin in `Address` usa `admin_company_id`, non `app_company_id` (che per un company_admin è null): la divergenza col campo `zone_id` è intenzionale (oc:8101)
- In `Address`, `->options()` e `->rules()` devono derivare dallo stesso Builder (`userTypeOptionsForCompany`): separarli fa divergere opzioni mostrate e valori accettati (oc:8101)
- Un'Action senza `canRun` è autorizzata su qualsiasi model: `Action::authorizedToRun()` restituisce `true` se `runCallback` manca, e l'endpoint delle actions carica il model senza policy. Con campi precompilati dal model, un `company_admin` vede i dati dei calendari di altre company: lega `canRun` alle policy (oc:9119)
- Nel form di Nova un Field `Text` ignora `asHtml()`: il valore finisce in un `<input>` e l'HTML si vede come testo. Per HTML in sola lettura nel form usa `Heading` (oc:9136)
- `Heading` mostra il suo meta `value` (impostato al nome nel costruttore), non il valore risolto: `resolveUsing` non ha effetto, l'HTML va passato con `withMeta(['value' => …])` (oc:9136)
- Le celle dell'index Nova hanno `whitespace-nowrap` se il Field non ha `wrapping = true`, e in 4.29.4 non c'è un metodo per impostarlo: un HTML che deve andare a capo resta su una riga sola. Imposta la proprietà, per esempio con `tap()` (oc:9136)
