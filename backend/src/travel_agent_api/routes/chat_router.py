import json
import logging

from fastapi import APIRouter, Depends, HTTPException
from fastapi.responses import StreamingResponse
from pydantic import BaseModel, Field
from travel_agent_api.services.agent_service import Agent  
from travel_agent_api.agent_identity import verify_identity

# Creazione di un nuovo router FastAPI
router = APIRouter()
logger = logging.getLogger(__name__)

# Definizione del modello di dati per la richiesta di chat
class ChatComplentionRequest(BaseModel):
    messages: list
    confirmed_stops: list[str] = Field(default_factory=list, max_length=50)
    
    model_config = {
        "json_schema_extra": {
            "example": { 
                "messages": [
                    {
                        "role": "user",  
                        "content": "Vorrei organizzare un viaggio a Roma"  
                    }
                ]
            }
        }
    }

@router.post("/travel-agent/stream")
def chat_completion_stream(request: ChatComplentionRequest, identity: str = Depends(verify_identity)):
    """Restituisce eventi JSON delimitati da newline durante la generazione."""
    def generate():
        try:
            for event in Agent(identity).stream(messages=request.messages, confirmed_stops=request.confirmed_stops):
                yield json.dumps(event, ensure_ascii=False) + "\n"
            yield json.dumps({"type": "done"}) + "\n"
        except Exception as exc:
            logger.error("Generazione della risposta in streaming non riuscita (%s).", type(exc).__name__)
            yield json.dumps({"type": "error"}) + "\n"

    return StreamingResponse(
        generate(),
        media_type="application/x-ndjson",
        headers={"Cache-Control": "no-cache", "X-Accel-Buffering": "no"},
    )

@router.post("/travel-agent")  
def chat_completion(request: ChatComplentionRequest, identity: str = Depends(verify_identity)):
    """
    Endpoint per la gestione delle richieste di chat.
    Processa i messaggi ricevuti e restituisce la conversazione aggiornata.
    """
    try:
        # Creazione di una nuova istanza dell'agente
        agent = Agent(identity)
        
        # Elaborazione dei messaggi con l'agente
        response = agent.run(messages=request.messages, confirmed_stops=request.confirmed_stops)
        
        # Partiamo dalla lista di messaggi ricevuti dalla richiesta
        updated_messages = list(request.messages)
        
        # Estraiamo il contenuto testuale in modo sicuro (gestendo oggetti LangChain, dizionari o stringhe)
        if hasattr(response, "content"):
            ai_content = response.content
        elif isinstance(response, dict):
            content_val = response.get("content", response.get("output", response))
            ai_content = getattr(content_val, "content", content_val)
        elif isinstance(response, list) and response:
            last_item = response[-1]
            ai_content = getattr(last_item, "content", last_item.get("content", str(last_item)) if isinstance(last_item, dict) else str(last_item))
        elif isinstance(response, str):
            ai_content = response
        else:
            ai_content = str(getattr(response, "content", response))

        if not isinstance(ai_content, str):
            ai_content = str(ai_content)
            
        # Aggiungiamo la risposta dell'IA alla lista dei messaggi
        updated_messages.append({
            "type": "ai",
            "content": ai_content
        })

        return updated_messages

    except Exception as exc:
        logger.error("Generazione della risposta non riuscita (%s).", type(exc).__name__)
        raise HTTPException(status_code=503, detail="Generazione della risposta non riuscita.") from None