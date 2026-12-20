# mv-consulting.it — istruzioni per Claude

Sito vetrina di MV Consulting S.r.l. **HTML statico + il modulo di contatto in PHP** (`contatti.php`, che usa
`invio-smtp.php` e il `config-smtp.php` scritto dal deploy).
Nessun database, nessun CMS, nessuna libreria, nessun passaggio di build: i file del
repository *sono* il sito. Si modifica un file, si fa push, il workflow pubblica.

Il `README.md` resta il documento per le persone: struttura dei file, procedura di
deploy, verifiche dopo la pubblicazione. Questo file dice come lavorare nel repository.

## Regole che non si violano

- **Solo tre domini esterni.** La `Content-Security-Policy` in `.htaccess` ammette
  Google Analytics, il pixel di Meta e l'Insight Tag di LinkedIn, e blocca tutto il
  resto: niente font Google, niente CDN, nessun altro script, e niente `'unsafe-inline'`
  sugli script (l'unico script in linea è ammesso col suo hash). Se una modifica
  introduce una risorsa esterna, o si cambia la CSP consapevolmente o il browser la blocca.
- **I cookie non tecnici partono solo col consenso.** Il consenso lo gestisce il
  modulo interno `assets/js/consenso.min.js` (copia di una release di
  `MarcoVanzo/plugin-cookie`, non si modifica qui), configurato in `assets/consenso.json`:
  è lui a caricare Analytics, Meta e LinkedIn, solo per le categorie accettate. Nell'HTML
  non va mai aggiunto un tag di terzi. Aggiungendo o togliendo uno strumento si
  aggiornano `assets/consenso.json` (cambiando `versione`), la CSP e il testo
  dell'informativa: la tabella dei cookie si rigenera da sola dalla configurazione.
- **Nessun passaggio di build.** Niente npm, niente bundler, niente preprocessori: lo
  stile sta tutto in `assets/css/style.css`, gli script in `assets/js/main.js` (più il
  modulo del consenso, che arriva già compilato).
- **Le animazioni rispettano `prefers-reduced-motion`.** Ogni nuova animazione va messa
  dentro la stessa media query delle altre.
- **Testi in italiano**, tono del sito: sobrio, in seconda persona, senza superlativi.
  Anche i messaggi di commit sono in italiano, minuscoli, con prefisso convenzionale
  (`feat:`, `fix:`, `docs:`, `chore:`).

## Dove stanno le cose

Grafica: leggi design-system/mv-consulting/MASTER.md prima di toccare style.css o index.html.

I contenuti sono direttamente in `index.html`; non esistono template né parziali. Le
schede progetto (`<article class="case">`) prendono i colori del brand dall'attributo
`style` (`--p`, `--p2`, `--p3`, `--tint`): per aggiungerne una si duplica l'articolo e
si cambiano i colori. I redirect dai vecchi indirizzi WordPress stanno in `.htaccess`.

`tools/` è materiale di lavoro — modelli delle grafiche per i post, immagini già
esportate, marchi originali — e il deploy lo esclude: quello che ci si mette non
finisce online. Se un file deve essere raggiungibile dai visitatori, non va lì.

## Come si verifica una modifica

Prima di dire che una modifica funziona:

```bash
.claude/scripts/anteprima.sh          # screenshot mobile + desktop della home
.claude/scripts/controlla.sh          # sintassi PHP, link interni, file mancanti, orfani
.claude/scripts/rete.py               # rete 3D dei riferimenti in .anteprima/rete.html
```

`anteprima.sh` avvia `php -S` sulla cartella e fotografa la pagina con il Chromium già
presente nell'ambiente: è l'unico modo per accorgersi di un impaginato rotto senza
avere il sito davanti. Le immagini finiscono in `.anteprima/` (fuori dal repository) e
vanno **mostrate all'utente con SendUserFile** (`display: "render"`), non solo citate.

`controlla.sh` gira anche su ogni PR (`.github/workflows/controlla.yml`): se è rosso,
non si fa il merge. Segnala come avviso i file che nessun altro file nomina: un file
nuovo va citato da qualche parte (doc, workflow, pagina), uno vecchio che nessuno
cita più è quasi sempre da togliere.

## Pubblicazione

Il deploy parte da solo a ogni push su `main` (`.github/workflows/deploy.yml`) e alla
fine controlla che il sito online risponda 200 e serva davvero la versione nuova.

In questo ambiente **`gh` non esiste**, e il server GitHub MCP non espone sempre gli
strumenti per le Actions: in diverse sessioni ci sono solo quelli su repository, PR e
issue. Quando ci sono, il workflow si avvia con `actions_run_trigger` e si segue con
`actions_list` / `actions_get` / `get_job_logs`; quando non ci sono, non c'è modo di
lanciarlo o di leggerne l'esito da qui — lo si dice invece di far finta di aver
verificato. Il push su `main` resta comunque la via normale: il deploy parte da solo.
Il repository è `MarcoVanzo/mv-consulting-sito`.

Il deploy è un'azione visibile all'esterno: **si chiede conferma prima di lanciarlo**,
salvo che sia stata la richiesta esplicita dell'utente.

**Il sito pubblicato non si vede da qui.** La rete in uscita della sessione può avere
`www.mv-consulting.it` fuori dagli indirizzi consentiti: le richieste tornano 403 o
non partono affatto. Non è un guasto del sito e non va riferito come tale — la verifica
che conta è il passo «Controllo del sito pubblicato» dentro il workflow, che gira sui
runner di GitHub. `controlla.sh --online` se ne accorge da solo e lo dice.

## Lavorare dal telefono

Le sessioni partono spesso dall'app o dal browser del telefono, dove leggere è
faticoso e ogni richiesta di conferma è un ostacolo. Quindi:

- **Rispondi corto.** Due o tre frasi e il risultato. Niente riepiloghi lunghi, niente
  elenchi di file toccati se il commit li racconta già.
- **Fai vedere, non descrivere.** Per qualunque modifica visibile, allega lo screenshot
  con `SendUserFile`. Una foto vale più di un paragrafo su uno schermo da 6 pollici.
- **Chiedi con `AskUserQuestion`,** non con domande aperte: sul telefono si tocca
  un'opzione, non si scrive un paragrafo.
- **Porta il lavoro fino in fondo:** modifica, verifica, commit e push sul ramo di
  lavoro, senza fermarti a chiedere se puoi committare. Sul telefono l'utente non è
  davanti alla tastiera per sbloccarti.
- **Non incollare file interi** nella risposta: cita `file:riga`.
- Le sessioni remote girano in un container effimero e ripartono da un clone pulito:
  quello che non è committato è perso. Per questo la configurazione in `.claude/` sta
  nel repository.
