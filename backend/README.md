# Planner Helper — Backend

API Python con FastAPI, LangChain/LangGraph e OpenAI per l'assistente di
Planner Helper. Per la configurazione dell'intero progetto vedi il
[README generale](../README.md).

## Funzioni dell'agente

L'agente usa il modello `gpt-4o` e può:

- rispondere in chat;
- consultare fornitori e itinerari dell'utente attraverso l'API interna Laravel;
- proporre itinerari e salvarli come bozze dopo conferma dell'utente;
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
dell'itinerario o gli orari dei mezzi per una data futura. I link Maps sono
divisi quando necessario; per i mezzi pubblici è fornito un link per tratto.
Le tappe vengono inviate a SerpApi. Quando viene usato il tool, l'app mostra
una scheda sintetica con tappe, distanze, tempi e link, anziché il testo libero
dell'AI; le indicazioni strada per strada restano consultabili su Maps. Le
tappe e i link presentati derivano dagli stessi dati. È comunque necessario
controllare che l'AI abbia fornito allo strumento le tappe richieste: la scheda
non verifica le scelte dell'utente né garantisce che i luoghi siano risolti
correttamente dal servizio esterno.

L'interfaccia di chat conserva le tappe confermate per conversazione e può
mostrare proposte di modifica da confermare o annullare, comprese le soste per
i pasti. Per un luogo generico il prompt richiede di cercare una sede precisa
o chiedere la zona se manca. Alcune dichiarazioni di modifica senza proposta
vengono sostituite da un avviso; il controllo sul testo non riconosce tutte le
possibili formulazioni e durante lo streaming può comparire testo provvisorio.
L'AI può interpretare male la richiesta, non inviare la proposta o
calcolare un percorso con tappe diverse: confrontare sempre lista e percorso.
Una proposta o un percorso non costituiscono una prenotazione; date e budget
non sono protetti da questa funzione. Le tappe confermate vengono inviate al
modello insieme al contesto della chat. Confermare o annullare avvia una nuova
risposta, che può comportare ulteriori chiamate e costi.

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
  `replace`, `stop_proposal`, `done` o `error`), usati dall'interfaccia per la risposta in streaming.
  `replace` sostituisce il testo precedente, per esempio con la scheda percorso.
  `stop_proposal` contiene le tappe proposte; Laravel le salva solo dopo `done`
  e non modifica le tappe confermate senza l'azione dell'utente.
- `POST /chat/travel-agent`: restituisce i messaggi con la risposta aggiunta,
  ma segnala errore se l'agente produce una proposta di tappe, perché non ha
  un'interfaccia per confermarla.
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
