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

    @model_validator(mode="before")
    @classmethod
    def close_loop_on_last_stop(cls, data):
        if isinstance(data, dict) and isinstance(data.get("tappe"), list):
            tappe, point = list(data["tappe"]), data.get("indice_ritorno")
            # Una tappa ripetuta (tranne il ritorno alla partenza) e' un errore: si tiene la prima.
            seen, unique, removed_before_point = set(), [], 0
            for index, stop in enumerate(tappe):
                key = stop.strip().casefold() if isinstance(stop, str) else None
                is_final_return = index == len(tappe) - 1 and index > 0 and key == (
                    tappe[0].strip().casefold() if isinstance(tappe[0], str) else None
                )
                if key is not None and key in seen and not is_final_return:
                    if isinstance(point, int) and index <= point:
                        removed_before_point += 1
                    continue
                seen.add(key)
                unique.append(stop)
            tappe = unique
            if isinstance(point, int):
                point -= removed_before_point
            data = {**data, "tappe": tappe, "indice_ritorno": point}
            # Un ritorno dall'ultima tappa significa tornare alla partenza.
            if len(tappe) >= 2 and isinstance(point, int) and point == len(tappe) - 1:
                data["tappe"] = [*tappe, tappe[0]]
        return data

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
