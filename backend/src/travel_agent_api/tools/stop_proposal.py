from langchain_core.tools import tool
from pydantic import BaseModel, Field, field_validator


class StopProposalInput(BaseModel):
    tappe: list[str] = Field(
        max_length=50,
        description="Elenco completo e ordinato delle tappe proposte; una lista vuota propone di rimuoverle tutte.",
    )

    @field_validator("tappe")
    @classmethod
    def validate_stops(cls, values: list[str]) -> list[str]:
        stops = [value.strip() for value in values]
        if any(not stop or len(stop) > 200 for stop in stops):
            raise ValueError("Ogni tappa deve avere un nome tra 1 e 200 caratteri.")
        return stops


@tool("proponi_tappe", args_schema=StopProposalInput)
def proponi_tappe(tappe: list[str]) -> dict:
    """Prepara una proposta di tappe; non conferma e non modifica il programma.

    Includi tutte le tappe del programma proposto, anche quelle gia' confermate
    che non cambiano. L'utente deve confermare o annullare tramite i pulsanti.
    """
    return {"tappe": tappe}
