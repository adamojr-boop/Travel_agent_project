import json
import logging
from typing import Literal

from fastapi import APIRouter, Depends, HTTPException
from fastapi.responses import StreamingResponse
from pydantic import BaseModel, Field, model_validator
from travel_agent_api.services.agent_service import Agent  
from travel_agent_api.agent_identity import verify_identity
from travel_agent_api.tools.itinerari_tool import SalvaBozzaInput
from travel_agent_api.services.usage import Usage, persist_usage, usage_scope

# Creazione di un nuovo router FastAPI
router = APIRouter()
logger = logging.getLogger(__name__)

# Definizione del modello di dati per la richiesta di chat
class ChatComplentionRequest(BaseModel):
    messages: list
    confirmed_stops: list[str] = Field(default_factory=list, max_length=50)
    return_stop_index: int | None = None
    mode: Literal["privato", "professionale"] = "privato"
    professional_proposal: SalvaBozzaInput | None = None
    review_in_progress: bool = False

    @model_validator(mode="after")
    def validate_return_stop(self):
        if self.return_stop_index is not None and not 0 < self.return_stop_index < len(self.confirmed_stops) - 1:
            raise ValueError("Il punto di ritorno deve essere una tappa intermedia.")
        if self.review_in_progress and self.mode != "professionale":
            raise ValueError("La revisione e' disponibile solo in modalita' professionale.")
        return self
    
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
        usage = Usage()
        status = "interrupted"
        try:
            events = iter(Agent(identity, request.mode, request.review_in_progress).stream(
                messages=request.messages, confirmed_stops=request.confirmed_stops,
                return_stop_index=request.return_stop_index,
                professional_proposal=request.professional_proposal.model_dump(exclude_none=True)
                if request.professional_proposal else None,
            ))
            while True:
                try:
                    with usage_scope(usage):
                        event = next(events)
                except StopIteration:
                    break
                yield json.dumps(event, ensure_ascii=False) + "\n"
            status = "completed"
            persist_usage(identity, usage, status)
            yield json.dumps({"type": "done"}) + "\n"
        except Exception as exc:
            status = "failed"
            logger.error("Generazione della risposta in streaming non riuscita (%s).", type(exc).__name__)
            yield json.dumps({"type": "error"}) + "\n"
        finally:
            if status != "completed":
                persist_usage(identity, usage, status)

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
    usage = Usage()
    status = "failed"
    try:
        # Creazione di una nuova istanza dell'agente
        agent = Agent(identity, request.mode, request.review_in_progress)
        
        # Elaborazione dei messaggi con l'agente
        with usage_scope(usage):
            response = agent.run(
                messages=request.messages, confirmed_stops=request.confirmed_stops,
                return_stop_index=request.return_stop_index,
            )
        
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

        status = "completed"
        return updated_messages

    except Exception as exc:
        logger.error("Generazione della risposta non riuscita (%s).", type(exc).__name__)
        raise HTTPException(status_code=503, detail="Generazione della risposta non riuscita.") from None
    finally:
        persist_usage(identity, usage, status)