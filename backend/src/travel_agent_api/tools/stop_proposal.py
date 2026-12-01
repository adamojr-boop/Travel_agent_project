from langchain_core.tools import tool
from pydantic import BaseModel, Field, field_validator, model_validator
from typing import Literal


class StopUpdateInput(BaseModel):
    tappe: list[str] = Field(
        max_length=50,
        description="Elenco completo e ordinato delle tappe richieste; una lista vuota le rimuove tutte.",
    )
    mezzo: Literal["a_piedi", "auto", "bicicletta", "mezzi_pubblici"] | None = Field(
        default=None,
        description="Mezzo indicato dall'utente nella conversazione, oppure null se non noto.",
    )
    indice_ritorno: int | None = Field(
        default=None,
        description="Indice a partire da zero della tappa in cui inizia il ritorno, solo se noto.",
    )

    @field_validator("tappe")
    @classmethod
    def validate_stops(cls, values: list[str]) -> list[str]:
        stops = [value.strip() for value in values]
        if any(not stop or len(stop) > 200 for stop in stops):
            raise ValueError("Ogni tappa deve avere un nome tra 1 e 200 caratteri.")
        return stops

    @model_validator(mode="after")
    def validate_return_point(self):
        if self.indice_ritorno is not None and not 0 < self.indice_ritorno < len(self.tappe) - 1:
            raise ValueError("Il punto di ritorno deve essere una tappa intermedia.")
        return self


@tool("aggiorna_tappe", args_schema=StopUpdateInput)
def aggiorna_tappe(tappe: list[str], mezzo: str | None = None, indice_ritorno: int | None = None) -> dict:
    """Registra le tappe soltanto quando l'utente ne ha richiesto la modifica.

    Includi tutte le tappe nell'ordine desiderato, mantenendo quelle invariate.
    Non usare per semplici suggerimenti o richieste ambigue.
    """
    return {"tappe": tappe, "mezzo": mezzo, "indice_ritorno": indice_ritorno}
