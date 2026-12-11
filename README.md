# Planner Helper

Planner Helper è un'applicazione in sviluppo per organizzare viaggi e
itinerari. Unisce una chat con assistente AI a un gestionale per itinerari
e fornitori: aiuta a raccogliere idee, costruire percorsi e preparare
proposte da controllare prima di condividerle.

**Stato:** progetto in sviluppo, non ancora pronto per un rilascio pubblico.
L'AI può commettere errori e l'app non effettua prenotazioni: luoghi, prezzi,
disponibilità, orari e servizi vanno sempre verificati.

## Indice

- [A chi è rivolta](#a-chi-è-rivolta)
- [Come funziona](#come-funziona)
- [Schermate](#schermate)
- [Cosa permette di fare](#cosa-permette-di-fare)
- [Scaletta di lavoro](#scaletta-di-lavoro)
- [Organizzazione](#organizzazione)
- [Installazione locale](#installazione-locale)
  - [Misurazione dei consumi](#misurazione-dei-consumi)
- [Avvio in sviluppo](#avvio-in-sviluppo)
- [Test E2E (Playwright)](#test-e2e-playwright)
- [Uso responsabile e sicurezza](#uso-responsabile-e-sicurezza)

## A chi è rivolta

- **Viaggiatori e persone che organizzano gite:** per esplorare idee, gestire
  tappe e ottenere percorsi e link Google Maps nella chat privata.
- **Professionisti che preparano viaggi o eventi:** per consultare il proprio
  archivio di itinerari e fornitori, rivedere proposte e creare bozze esportabili
  in PDF.

## Come funziona

1. **Accedi e apri una chat.** La registrazione richiede un codice d'invito;
   le conversazioni sono conservate nell'account.
2. **Scegli una modalità.** In **Privato** puoi chiedere un percorso e
   modificarne le tappe in chat. Per esempio: «Calcola Roma → Vieste → Roma
   in auto». Per alcuni percorsi l'app chiede dove inizia il ritorno prima
   di separare i link.
3. **Prepara una proposta professionale.** In **Professionale** descrivi il
   viaggio; l'assistente può consultare il tuo archivio e preparare una
   proposta. Apri **Rivedi e conferma l'itinerario**, controlla e modifica i
   dati, poi scegli se salvare la bozza. Da Itinerari puoi scaricarne il PDF.
4. **Verifica sempre i risultati.** Le ricerche e i calcoli possono usare
   OpenAI e SerpApi e consumare crediti. I dati restituiti non garantiscono
   disponibilità, prezzi attuali, prenotazioni o fattibilità del programma.

L'interfaccia usa Laravel e Livewire; il backend FastAPI usa LangChain e
OpenAI. SerpApi fornisce risultati di ricerca Google per luoghi, voli, hotel
e percorsi. La cronologia e i dati necessari alla risposta
possono essere inviati ai servizi esterni.

## Schermate

### Chat privata

![Percorso nella chat privata](docs/screenshots/chat-privata.png)

### Itinerario professionale

![Modifica di un itinerario professionale](docs/screenshots/itinerario-professionale.png)

## Cosa permette di fare

- Conversare con l'assistente e conservare più chat, con titoli e chat fissate.
- Consultare itinerari per tipologia, regione e fornitore; modificarli, gestirne
  lo stato ed esportarli in PDF.
- Gestire fornitori e filtrarli per nome, ambito e regione.
- Chiedere al bot di cercare fornitori e itinerari del proprio archivio e di
  preparare una bozza di itinerario. Il salvataggio è previsto dopo conferma.
- Cercare luoghi, ristoranti e attrazioni tramite Google Maps e SerpApi, anche
  su iniziativa dell'assistente durante la pianificazione. Le ricerche possono
  consumare crediti e i risultati richiedono verifica.
- Calcolare tragitti tra tappe tramite SerpApi e creare link Google Maps; se
  il mezzo non è indicato, l'assistente dovrebbe chiederlo prima del calcolo.
  Quando viene calcolato un percorso, una scheda mostra le tappe, i tempi e i
  link prodotti dallo strumento. Se il punto di ritorno è noto, mostra link
  distinti per andata e ritorno; percorsi più lunghi possono richiedere più
  link. Verificare le tappe in Maps: tempi e distanze non verificano la
  fattibilità della giornata.
  In modalità privata, un percorso chiuso con una sola tappa intermedia usa
  automaticamente quella tappa come punto di ritorno. Per un nuovo percorso
  chiuso con più tappe, l'app chiede di confermare il punto di ritorno e
  propone due opzioni; si può anche indicare un'altra tappa. Dopo la conferma
  aggiorna i link senza ricalcolare distanze e tempi, se il mezzo è disponibile;
  altrimenti lo chiede. I ritorni già salvati sono mantenuti.
- In una chat privata senza tappe salvate, un unico percorso calcolato viene
  salvato nella chat per poterlo modificare, salvo richiesta di non salvarlo.
  Se sono mostrate più alternative,
  scegliere quale mantenere; le tappe già salvate non vengono sostituite dal
  solo calcolo di un altro percorso.
- Conservare per ogni chat un elenco di tappe aggiornabile con richieste in
  chat. Il punto di ritorno noto viene conservato insieme alle tappe; nelle chat
  precedenti potrebbe essere necessario indicarlo nuovamente. Se il mezzo è noto,
  ogni modifica ricalcola il percorso e può consumare
  crediti SerpApi per ogni tratto; se il calcolo fallisce, le tappe restano
  aggiornate e viene mostrato un avviso. Le vecchie proposte non approvate non
  vengono applicate automaticamente. Svuotare la chat cancella tappe, punto di ritorno e
  proposte; eliminare l'account cancella le chat associate.
- Scegliere nella chat la modalità **Privato** (predefinita) o
  **Professionale**. La prima gestisce le tappe della chat; la seconda prepara
  itinerari da rivedere e modificare prima di salvare una bozza. Cambiare
  modalità non cancella la cronologia: per viaggi diversi è preferibile una
  nuova chat. Le tappe private non vengono trasferite automaticamente alla
  bozza professionale.
- In modalità professionale la proposta strutturata è conservata nella chat;
  scegliere in chat **Rivedi e conferma l'itinerario**, controllare date e servizi e usare
  **Conferma e salva bozza**. Il pulsante **Torna alla chat** conserva anche
  modifiche incomplete senza creare la bozza. Finché sono presenti, completarle
  in revisione o scartarle prima di modificarle con il bot. Se si esce in altro
  modo senza usare il pulsante, le ultime modifiche possono andare perse.
  Svuotare la chat elimina la proposta e la revisione in corso.
  La proposta è generata dall'AI e può contenere errori o servizi non richiesti:
  l'utente deve verificarla prima di salvarla e prima di inviare il PDF.
  Le nuove proposte non includono introduzioni dei giorni o descrizioni dei servizi
  generate automaticamente; questi testi possono essere inseriti nella revisione.
- Scaricare il PDF di una bozza nella sezione Itinerari. Il documento non
  aggiunge note o inclusioni generiche e non importa automaticamente le
  descrizioni dei fornitori. Controllare i servizi e le informazioni salvate
  prima dell'invio. Il documento distingue le bozze dagli itinerari segnati
  come confermati e chiarisce che le notti non indicano un hotel incluso.
- Registrarsi con un codice d'invito: chat, itinerari e fornitori sono associati
  al singolo utente.

Il bot dispone di tre esempi strutturali condivisi, non
visualizzati nell'elenco degli itinerari.

## Scaletta di lavoro

Questa lista distingue il lavoro già verificato da quello ancora da completare.
L'app è in sviluppo: non è ancora pronta per un rilascio pubblico.

### Fatto

- [x] Aggiornare le dipendenze e verificare audit, test e build. Gli audit
  fotografano le vulnerabilità note al momento del controllo e vanno ripetuti.
- [x] Rendere conservative le migrazioni a rischio e verificare la migrazione
  su una copia prima di applicarla al database originale.
- [x] Aggiungere un avviso privacy richiudibile nella chat.
- [x] Aggiungere la cancellazione dell'account e dei dati associati nell'app,
  con conferma e test anche su MySQL isolato.
- [x] Individuare i principali dati inviati a OpenAI e SerpApi e controllare
  le impostazioni e le condizioni di conservazione disponibili.
- [x] Implementare una suite E2E automatizzata con Playwright (12 test) per
  verificare autenticazione, sicurezza API interna, navigazione e isolamento
  tra account separati.

### Da fare

1. **Privacy e dati**
   - [ ] Definire chi saranno i tester, quali dati potranno usare e predisporre
     un'informativa adeguata.
   - [ ] Progettare la gestione futura di importi, budget e stato dei pagamenti
     senza dati di carta, e di indicazioni generiche sulle esigenze senza diagnosi
     o dettagli medici. Anche indicazioni generiche possono rivelare dati
     sanitari: verificare protezioni e limiti prima di usare dati reali.
   - [ ] Definire conservazione e cancellazione di chat, log, backup, copie di
     prova e dati presso i servizi esterni; verificare provenienza e permessi
     degli esempi utilizzati dall'AI.
   - [x] Configurare la rotazione dei nuovi log Laravel: fino a 14 file
     giornalieri. I file possono restare più di 14 giorni se non avviene una
     nuova rotazione; il vecchio `laravel.log` richiede gestione separata.
   - [ ] Gestire manualmente backup locali settimanali, conservando quelli
     vecchi per 30 giorni come obiettivo, senza eliminare l'unico backup
     verificato; valutare più avanti automazione e copie esterne.
2. **Errori e limiti della chat**
   - [x] Segnalare gli errori di generazione senza mostrare dettagli interni o
     salvare risposte interrotte; mantenere il messaggio dell'utente.
   - [x] Limitare a 10 richieste di risposta per account al minuto, con avviso
     e tempo di attesa. Il limite richiede una cache condivisa tra i server.
   - [x] Limitare i nuovi messaggi a 4.000 caratteri, senza modificare la
     cronologia esistente.
   - [ ] Gestire chiaramente errori e indisponibilità dei servizi, senza
     mostrare dettagli interni agli utenti; verificare i casi rimanenti.
   - [ ] Verificare input, limiti di messaggi e richieste, protezioni dagli abusi
     e conferma prima del salvataggio delle bozze.
3. **Costi e cronologia**
   - [x] Predisporre la misurazione dei consumi per richiesta e utente e
     verificarla con servizi simulati e MySQL isolato.
   - [ ] Verificare la misurazione in chat, confrontarla con i dati dei
     fornitori e definire limiti adeguati ai test.
   - [ ] Configurare lo scheduler per la pulizia delle metriche oltre 30 giorni.
   - [ ] Gestire la crescita della cronologia e del contesto inviato al modello,
     verificando impatto su qualità delle risposte, tempi e costi.
   - [ ] Ripetere i test dei riassunti con conversazioni lunghe e dati fittizi,
     verificando date, budget, scelte confermate e omissioni; misurare qualità
     e costi prima di valutare l'attivazione automatica.
4. **Liste e prestazioni**
   - [x] Aggiungere paginazione a itinerari e fornitori (12 elementi per pagina).
   - [ ] Verificare le prestazioni con archivi più grandi.
5. **Informazioni e affidabilità AI**
   - [ ] Provare nella chat la ricerca di luoghi tramite SerpApi, anche durante
     la pianificazione, e verificare fonti, pertinenza e consumo dei crediti.
   - [ ] Provare nella chat i percorsi tra tappe, la scelta del mezzo e i link
     Maps, verificando consumi, coerenza e gestione dei tratti non disponibili.
   - [ ] Verificare in una chat reale le modifiche dirette alle tappe e il
     ricalcolo automatico. L'AI può interpretare male la richiesta o non
     applicare una modifica: verificare sempre tappe e risultato. Date e
     budget non sono protetti da questa funzione; non effettua prenotazioni.
     L'inserimento geografico usa distanze in linea d'aria, non deviazioni
     stradali; nomi simili possono richiedere chiarimenti. Testare anche tappe
     vicine ma distinte, più aggiunte e località non trovate.
   - [ ] Chiarire da dove provengono le informazioni e quanti esempi usa
     l'assistente; verificare pertinenza, permessi e dati condivisi.
   - [ ] Distinguere esempi, dati dell'archivio e risultati esterni; rendere
     chiari fonte, aggiornamento e incertezza di prezzi e disponibilità.
6. **Isolamento degli account**
   - [ ] Verificare con test tra utenti separati l'accesso a chat, itinerari,
     fornitori e API, comprese modifica e cancellazione.
   - [ ] Decidere se e come consentire eventuali dati condivisi o collaborazione,
     mantenendo espliciti i confini di accesso.
7. **Produzione e gestione operativa**
   - [ ] Prima di condividere un link per test privati, verificare accessi,
     HTTPS, esposizione dei servizi, segreti e limiti d'uso.
   - [ ] Rimandare la scelta di hosting a pagamento; prima del rilascio definire
     deploy, monitoraggio, backup e ripristino.
8. **Rifinitura e preparazione al mercato**
   - [ ] Allineare il branding a Planner Helper e valutare la rimozione di codice
     inutilizzato dopo averne verificato i riferimenti.
   - [ ] Raccogliere feedback dai tester e verificare flussi, qualità dei
     risultati, accessibilità, sicurezza e rischi residui prima del lancio.

## Organizzazione

| Cartella | Contenuto |
|---|---|
| [frontend](./frontend/README.md) | Applicazione Laravel/Livewire, database e PDF |
| [backend](./backend/README.md) | API FastAPI, agente e strumenti |
| [e2e](./e2e/package.json) | Suite di test end-to-end con Playwright e TypeScript |
| [docs](./docs/README.md) | Note sulla documentazione e sugli esempi locali |

## Installazione locale

Servono PHP 8.3 o superiore, Composer, Node.js 20.19+ (serie 20) o 22.12+
con npm, Python 3.10 o superiore, Poetry e un database raggiungibile. Sono
necessarie una chiave OpenAI e, per ricerche e percorsi, una chiave SerpApi.
L'uso di questi servizi può comportare costi.

I comandi seguenti sono per PowerShell, eseguiti nelle rispettive cartelle.
Se esiste già un file `.env`, modificarlo senza sovrascriverlo.

### 1. Backend

Da `backend`:

```powershell
poetry install
Copy-Item .env.example .env
```

In `backend\.env` impostare `OPENAI_API_KEY`, `SERPAPI_API_KEY` e un
`INTERNAL_API_TOKEN` lungo, casuale e riservato. Lasciare
`LARAVEL_API_URL=http://127.0.0.1:8002/api/internal` per l'avvio locale sotto.

### 2. Frontend e database

Da `frontend`:

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
npm install
```

In `frontend\.env` configurare il database con le proprie impostazioni `DB_*`,
`FASTAPI_URL=http://127.0.0.1:8001`, lo stesso `INTERNAL_API_TOKEN` del backend
e un `REGISTRATION_INVITE_CODE` robusto, riservato e diverso dal token.
Il modello usa MySQL: creare prima il database indicato nella configurazione.

Su un'installazione con dati esistenti, fermare i servizi e le scritture, fare
un backup completo e verificare il ripristino prima di migrare.

```powershell
php artisan migrate
```

Le vecchie voci degli itinerari vengono conservate e copiate come servizi
«Da classificare» in un giorno provvisorio;
la data di inizio viene usata se disponibile, altrimenti resta da definire.
Verificare manualmente giorno, tipo e valuta. Il subtotale originale resta
nella tabella `itinerario_voci` e non viene convertito.

Se un itinerario ha già sia giorni sia vecchie voci, oppure una voce non può
essere convertita in sicurezza, la conversione si interrompe senza modificare
i dati della conversione: controllare il messaggio e risolvere il caso prima
di ripetere `php artisan migrate`. Una migrazione distruttiva già eseguita in
passato non può recuperare dati cancellati: occorre un backup precedente.
Il rollback della conversione è bloccato perché potrebbe eliminare modifiche;
anche il rollback della migrazione dei giorni è bloccato se perderebbe dati.
Il rollback delle colonne delle tappe è bloccato se contengono tappe o proposte.
Altri rollback possono comunque eliminare dati: non eseguirli senza backup e
verifica preventiva. Non usare `migrate:fresh` o `migrate:reset` su database
con dati da conservare.

I seeder sono facoltativi e caricano dati tratti dagli esempi:

```powershell
php artisan db:seed
```

Eseguirli **solo prima della prima registrazione**, dopo aver controllato i
dati: la prima registrazione assegna all'utente i dati preesistenti non
assegnati e successivamente i seeder vengono bloccati per proteggerli.
Senza seeder si parte con un archivio inizialmente vuoto.

### Misurazione dei consumi

La migrazione `create_chat_usage_table` predispone conteggi tecnici per singola
richiesta e utente: chiamate OpenAI e SerpApi, errori, token input/output e
token input da cache quando disponibili. Non salva messaggi, prompt, luoghi
o risultati. L'ID utente è comunque un dato personale; gestire accessi,
informativa e backup di conseguenza. Le rilevazioni sono eliminate anche
quando viene eliminato l'account.

Dopo aver applicato la migrazione in sicurezza, da `frontend` un amministratore
con accesso al terminale può consultare gli ultimi 30 giorni:

```powershell
php artisan usage:report
php artisan usage:report --user=1 --details
```

Il report mostra le chiamate osservate, non una fattura: retry interni,
cache e regole dei fornitori possono produrre conteggi diversi. I token mancanti
segnalano chiamate senza dati completi; errori, interruzioni o indisponibilità
del salvataggio possono rendere le statistiche incomplete. Il modello attuale
è `gpt-4o`; i dati non calcolano costi in valuta. Un errore di salvataggio è
registrato nel log backend, senza interrompere la risposta della chat.

La pulizia oltre 30 giorni è programmata giornalmente e viene eseguita anche
alla registrazione di nuove rilevazioni. Per garantirla quando l'app è inattiva
occorre configurare ed eseguire il scheduler Laravel; altrimenti i dati possono
rimanere più a lungo. È possibile eseguire `php artisan usage:prune` manualmente.
La pulizia non modifica backup o log preesistenti. Il rollback della nuova
migrazione elimina tutte le rilevazioni.

## Avvio in sviluppo

Da Git Bash nella radice, `./start-dev.sh` avvia i servizi seguenti. Lo script
è pensato per Windows, richiede `backend\.venv313` e usa PHP da Laragon o dal
PATH; è possibile specificarlo con `PHP_BIN`. Arrestare con `Ctrl+C`.

| Servizio | Indirizzo locale |
|---|---|
| Laravel, interfaccia | `http://127.0.0.1:8000` |
| Laravel, API interna | `http://127.0.0.1:8002` |
| FastAPI | `http://127.0.0.1:8001` |
| Vite | indirizzo mostrato nel terminale |

Poetry può utilizzare un ambiente virtuale diverso da `.venv313`: in tal caso
usare l'avvio manuale descritto nei README specifici, oppure predisporre
quell'ambiente per lo script. La seconda istanza Laravel consente al bot di
chiamare l'API interna mentre la prima gestisce la chat.

Aprire l'interfaccia e registrare il primo utente con il codice d'invito.
La password deve avere almeno 12 caratteri. Non è previsto un recupero
automatico via email; custodire le credenziali in modo sicuro. Per impedire
nuove registrazioni, rimuovere il codice dalla configurazione; cambiarlo
invalida invece il codice precedente.
Dopo modifiche alla configurazione riavviare i servizi e, se necessario,
eseguire `php artisan config:clear` da `frontend`.

## Test E2E (Playwright)

La cartella `e2e` contiene 12 test automatici end-to-end scritti in TypeScript
con Playwright. Verificano raggiungibilità e protezione dell'API interna,
validazioni di registrazione e login, isolamento tra account diversi,
gestione dell'avviso privacy, limite di 4.000 caratteri, cambio modalità
Privato/Professionale e navigazione tra Chat, Itinerari e Fornitori.

Prima di eseguire i test, assicurarsi che i servizi locali siano avviati
tramite `./start-dev.sh` e che `REGISTRATION_INVITE_CODE` sia configurato
in `frontend\.env`.

Da `e2e`:

```bash
npm install
npx playwright install chromium
npm test
```

Comandi aggiuntivi disponibili in `e2e/package.json`:

- `npm run test:ui` — apre l'interfaccia interattiva di Playwright
- `npm run test:report` — mostra l'ultimo report HTML dei test
- `npm run test:clean` — rimuove `.auth-user.json`, `test-results` e `playwright-report`

Per evitare di superare il rate limit di registrazione (`throttle:5,1`),
l'helper di autenticazione riutilizza un utente di test locale salvato in
`e2e/.auth-user.json` (ignorato da Git).

## Uso responsabile e sicurezza

- Controllare sempre disponibilità, prezzi e contenuti generati dal bot:
  l'AI può commettere errori e gli esempi non sono preventivi.
- Le richieste al bot e i dati utilizzati per rispondere possono essere inviati
  a servizi esterni; non inserire informazioni che non si è autorizzati a
  condividere.
- Durante i test usare dati fittizi, senza dati sanitari, altri dati sensibili
  o dati di pagamento. L'avviso in chat non blocca l'invio né sostituisce
  un'informativa privacy o le necessarie verifiche prima di usare dati reali.
- Dal menu utente è possibile eliminare l'account, confermando con la password:
  l'operazione elimina chat, itinerari e fornitori associati nel database.
  È bloccata se fornitori dell'utente sono collegati a itinerari di altri utenti.
  Backup, log e dati eventualmente conservati dai servizi esterni richiedono
  una gestione separata. Le sessioni su file possono restare fino alla scadenza,
  ma non consentono l'accesso a un account eliminato.
- La configurazione qui descritta è **per sviluppo locale**. Mantenere FastAPI
  e l'API interna su reti private; per accesso remoto servono HTTPS e
  protezione del traffico tra servizi. Disattivare `APP_DEBUG` in produzione e
  configurare cookie sicuri.
- Conservare backup periodici del database fuori dal PC e provare il
  ripristino in un ambiente separato. Per i dettagli del database fare
  riferimento alla documentazione del motore utilizzato.

Per test e dettagli tecnici consultare i README del
[frontend](./frontend/README.md) e del [backend](./backend/README.md).
