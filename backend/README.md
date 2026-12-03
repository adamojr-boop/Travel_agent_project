# Planner Helper — Backend

API Python con FastAPI, LangChain/LangGraph e OpenAI per l'assistente di
Planner Helper. Per la configurazione dell'intero progetto vedi il
[README generale](../README.md).

## Funzioni dell'agente

L'agente usa il modello `gpt-4o` e può:

- rispondere in chat;
- consultare fornitori e itinerari dell'utente attraverso l'API interna Laravel;
- preparare proposte professionali da rivedere e salvare come bozze
  nell'interfaccia dopo conferma dell'utente;
- consultare tre esempi strutturali condivisi di viaggi e matrimoni;
- utilizzare strumenti per ricerche di voli, hotel, luoghi e percorsi tramite
  SerpApi e per informazioni storiche e pianificazione.

La selezione degli strumenti dipende dalla richiesta e dall'agente. Per luoghi,
ristoranti e attrazioni l'agente può usare Google Maps tramite SerpApi anche
propositivamente durante la pianificazione. Le ricerche consumano la quota
SerpApi quando applicabile e i termini cercati vengono condivisi con il
servizio; il prompt richiede di non includere dati personali non necessari.
I risultati possono essere incompleti o non vicini alla zona richiesta.
Verificare sempre risultati, orari, prezzi e disponibilità. Le indicazioni sulle
fonti nel prompt non garantiscono che l'AI le riporti sempre correttamente.
Il prompt contiene anche un esempio concreto:
controllarne il contenuto prima di pubblicare o usare il progetto.

Per i percorsi l'agente dovrebbe chiedere il mezzo se non è già stato indicato.
Il tool richiede da 2 a 12 tappe per chiamata e interroga SerpApi per ogni
tratto: i gruppi più lunghi richiedono più chiamate, ripetendo la tappa di
confine. Le ricerche possono consumare crediti anche quando il calcolo
successivo di un altro tratto fallisce. Tempi e indicazioni sono stime della
ricerca, non includono visite o attese e non garantiscono la fattibilità
dell'itinerario o gli orari dei mezzi per una data futura. Se l'utente ha
indicato il punto d'inizio del ritorno, vengono creati collegamenti distinti
per andata e ritorno; altrimenti eventuali segmenti sono etichettati come
tratti, senza indovinare il punto di ritorno. I link per auto, bici e pedoni
contengono al massimo tre tappe intermedie, per i browser mobili; percorsi più
lunghi o URL troppo lunghi richiedono ulteriori link. Per i mezzi pubblici è
fornito un link per tratto. Verificare le tappe effettivamente aperte in Maps.
Le tappe vengono inviate a SerpApi. Quando viene usato il tool, l'app mostra
una scheda sintetica con tappe, distanze, tempi e link; se è richiesto anche
un programma, il modello lo produce separatamente e può richiedere un'ulteriore
chiamata OpenAI. Il programma è generato dall'AI e va verificato; se la sua
generazione fallisce, l'app lo segnala senza nascondere la scheda disponibile.
Le indicazioni strada per strada restano consultabili su Maps. Le
tappe e i link presentati derivano dagli stessi dati. È comunque necessario
controllare che l'AI abbia fornito allo strumento le tappe richieste: la scheda
non verifica le scelte dell'utente né garantisce che i luoghi siano risolti
correttamente dal servizio esterno.
Per alcune richieste esplicite di rimandare il percorso, se l'AI non usa lo
strumento, l'app tenta nuovamente di calcolarlo sulle tappe salvate: il tentativo
può comportare ulteriori chiamate al modello e consumi SerpApi. Il controllo
sulla formulazione della richiesta non copre tutte le frasi possibili.
Se l'AI include un link di percorso non calcolato dallo strumento, il link
viene rimosso dalla risposta finale, preservando il resto del testo, e viene
mostrato un avviso. Il testo provvisorio in streaming può precedere il controllo.

L'interfaccia conserva le tappe di ogni chat e le aggiorna su richiesta, senza
pulsanti di conferma. Conserva anche il punto di ritorno noto e lo mantiene
quando la tappa rimane univocamente identificabile; se viene rimossa o diventa
ambigua, il punto viene dimenticato. Nelle chat precedenti potrebbe essere
necessario indicarlo nuovamente. Se il mezzo è noto e ci sono almeno due tappe, ricalcola
il percorso dalle stesse tappe; in caso di errore mantiene le tappe e avvisa.
Il ricalcolo usa SerpApi per ciascun tratto e può consumare crediti. Le vecchie
proposte non approvate non vengono applicate automaticamente.
Per un luogo generico il prompt richiede di cercare una sede precisa o chiedere
la zona se manca. L'AI può interpretare male la richiesta, modificare tappe
indesiderate o non inviare l'aggiornamento: confrontare sempre lista e percorso.
Alcune dichiarazioni di modifica non effettuata vengono sostituite da un avviso,
ma il controllo sul testo non copre tutte le formulazioni e durante lo streaming
può comparire testo provvisorio. Il percorso non è una prenotazione; date e
budget non sono protetti da questa funzione. Le tappe vengono inviate al modello.

La modalità della chat è esplicita: `privato` (predefinita) abilita
`aggiorna_tappe`, mentre `professionale` abilita `prepara_proposta_itinerario`
e mantiene i dettagli del programma anche quando si calcola un percorso.
Le tappe private non vengono trasmesse come tappe salvate in modalità
professionale né sincronizzate con le bozze. La cronologia resta visibile
quando si cambia modalità: per viaggi diversi è preferibile usare chat diverse.
La proposta strutturata è conservata nella chat e deve essere aperta, verificata
e salvata esplicitamente dall'interfaccia; l'agente non salva direttamente la
bozza. Le modifiche incomplete conservate tornando alla chat sono protette:
finché non vengono completate o scartate, l'agente non può sovrascrivere la
proposta. Il tool richiede date valide e ordinate, ma non verifica tecnicamente che
siano state effettivamente comunicate dall'utente. Anche la richiesta di consenso
per servizi aggiuntivi e le modifiche chieste in chat dipendono dal modello:
controllare sempre date, categorie e servizi nella schermata di revisione.
Le nuove proposte non includono introduzioni dei giorni o descrizioni dei servizi
generate dall'AI: possono essere aggiunte manualmente nella revisione.
Il PDF non inserisce automaticamente inclusioni o note
generiche né descrizioni dei fornitori; i dati salvati vanno comunque verificati.
Nelle richieste riconosciute come solo percorso la risposta mostra le schede
senza ripetere il testo del modello; altre formulazioni possono ancora duplicare
informazioni e il testo provvisorio in streaming può precedere la scheda.

## Installazione

Servono Python 3.10 o superiore, Poetry e chiavi API OpenAI e SerpApi.
Da `backend`, in PowerShell:

```powershell
poetry install
Copy-Item .env.example .env
```

Se `.env` esiste già, non sovrascriverlo. Configurare:

| Variabile | Scopo |
|---|---|
| `OPENAI_API_KEY` | Accesso al modello OpenAI |
| `SERPAPI_API_KEY` | Ricerche di voli, hotel, luoghi e percorsi |
| `INTERNAL_API_TOKEN` | Segreto condiviso con Laravel, identico su entrambi i servizi |
| `LARAVEL_API_URL` | URL dell'API interna, localmente `http://127.0.0.1:8002/api/internal` |

Non versionare le credenziali. Il codice d'invito è configurato solo nel
frontend e deve essere distinto dal token interno.

## Avvio

Da `backend`:

```powershell
poetry run uvicorn travel_agent_api.main:app --host 127.0.0.1 --port 8001 --reload
```

Avviare anche Laravel e Vite seguendo il
[README frontend](../frontend/README.md). Lo script
[`start-dev.sh`](../start-dev.sh) avvia tutti i servizi da Git Bash, ma richiede
lo specifico ambiente `backend/.venv313`.

FastAPI espone la documentazione locale su `http://127.0.0.1:8001/docs`.
Gli endpoint di chat richiedono l'header `X-Agent-Identity` firmato da Laravel:
non è sufficiente inviare soltanto il corpo della richiesta tramite `/docs`.

## Integrazione

- `POST /chat/travel-agent/stream`: eventi JSON delimitati da newline (`chunk`,
  `replace`, `stops_update`, `return_point`, `professional_proposal`, `done`
  o `error`), usati dall'interfaccia per la risposta in streaming.
  `replace` sostituisce il testo precedente, per esempio con la scheda percorso.
  `stops_update` contiene tappe e punto di ritorno aggiornati; `return_point`
  registra il punto scelto senza modificare le tappe; `professional_proposal`
  contiene la proposta da rivedere. Laravel li salva solo dopo
  `done` e verifica la revisione per evitare modifiche basate su dati obsoleti.
  Il campo `mode` accetta `privato` o `professionale` e in assenza è `privato`.
  `professional_proposal` contiene la proposta corrente solo in modalità professionale;
  `review_in_progress` disabilita lo strumento che modifica la proposta.
- `POST /chat/travel-agent`: restituisce i messaggi con la risposta aggiunta,
  ma segnala errore se l'agente aggiorna tappe o punto di ritorno, perché non li può salvare.
- Le chiamate dal bot all'API interna Laravel includono un token condiviso e
  l'identità firmata dell'utente; il gestionale limita i dati a quell'utente.

In caso di errore durante la generazione, l'interfaccia mostra un avviso
generico e non salva la risposta incompleta. Il messaggio dell'utente resta
salvato. I servizi interni non devono essere esposti pubblicamente; la
configurazione di sviluppo non è una guida completa al deployment.

## Struttura e test

```text
src/travel_agent_api/
├── main.py                 App FastAPI
├── agent_identity.py       Verifica dell'identità e header interni
├── routes/                 Endpoint chat
├── services/               Configurazione dell'agente
└── tools/                  Strumenti per ricerca, esempi e itinerari
tests/                      Test dell'identità e degli esempi condivisi
```

Da `backend`:

```powershell
poetry run python -m unittest discover -s tests
```

I test presenti usano mock per i servizi esterni; non sostituiscono una prova
reale della chat con le chiavi configurate.
