import os
import re
from itertools import permutations
from math import asin, cos, radians, sin, sqrt
from typing import Literal

from langchain_core.tools import tool
from pydantic import BaseModel, Field, field_validator
from serpapi import GoogleSearch
from travel_agent_api.services.usage import serp_result


class StopOrderInput(BaseModel):
    tappe: list[str] = Field(
        min_length=3,
        max_length=9,
        description="Tappe con la partenza per prima. Le tappe dopo la prima possono essere riordinate.",
    )

    @field_validator("tappe")
    @classmethod
    def validate_stops(cls, values: list[str]) -> list[str]:
        stops = [value.strip() for value in values]
        if any(not stop or len(stop) > 200 for stop in stops):
            raise ValueError("Ogni tappa deve avere un nome tra 1 e 200 caratteri.")
        return stops


def _coordinate(luogo: str) -> tuple[float, float] | None:
    try:
        search = GoogleSearch({
            "api_key": os.getenv("SERPAPI_API_KEY"),
            "engine": "google_maps",
            "type": "search",
            "hl": "it",
            "q": luogo,
        })
        search.timeout = 20
        response = serp_result(search)
    except Exception:
        return None
    places = response.get("local_results") or ([response["place_results"]] if response.get("place_results") else [])
    first = places[0] if isinstance(places, list) and places and isinstance(places[0], dict) else {}
    gps = first.get("gps_coordinates")
    if isinstance(gps, dict) and isinstance(gps.get("latitude"), (int, float)) and isinstance(gps.get("longitude"), (int, float)):
        return gps["latitude"], gps["longitude"]
    return None


def _km(a: tuple[float, float], b: tuple[float, float]) -> float:
    lat1, lon1, lat2, lon2 = map(radians, (*a, *b))
    h = sin((lat2 - lat1) / 2) ** 2 + cos(lat1) * cos(lat2) * sin((lon2 - lon1) / 2) ** 2
    return 12742 * asin(sqrt(h))


@tool("ordina_tappe", args_schema=StopOrderInput)
def ordina_tappe(tappe: list[str]) -> dict:
    """Riordina geograficamente le tappe dopo la prima, minimizzando la distanza totale.

    Usalo solo quando l'utente ha lasciato a te l'ordine delle tappe, prima di
    aggiornare le tappe o calcolare il percorso. Non usarlo se l'utente ha indicato un ordine.
    Consuma una ricerca per tappa. Se una tappa non e' localizzabile mantiene l'ordine originale.
    """
    coords = [_coordinate(stop) for stop in tappe]
    if any(point is None for point in coords):
        return {"tappe": tappe, "riordinate": False, "nota": "Tappe non localizzabili: ordine invariato."}

    def length(order):
        path = [0, *order]
        return sum(_km(coords[a], coords[b]) for a, b in zip(path, path[1:]))

    best = min(permutations(range(1, len(tappe))), key=length)
    ordered = [tappe[0]] + [tappe[index] for index in best]
    return {"tappe": ordered, "riordinate": ordered != tappe, "nota": "Ordine geografico calcolato sulle coordinate."}


class AddStopInput(BaseModel):
    luogo: str = Field(min_length=1, max_length=200, description="Unica tappa da aggiungere, con una localita' precisa.")
    tratto: Literal["andata", "ritorno"] = Field(description="Tratto del viaggio in cui inserire la tappa.")
    mezzo: Literal["a_piedi", "auto", "bicicletta", "mezzi_pubblici"] | None = Field(
        default=None, description="Mezzo indicato dall'utente, oppure null se non noto.",
    )

    @field_validator("luogo")
    @classmethod
    def validate_place(cls, value: str) -> str:
        value = value.strip()
        if not value:
            raise ValueError("La tappa deve avere un nome.")
        return value


DEVIAZIONE_ALTA_KM = 100


QUALIFICHE_PARCO = {"nazionale", "regionale", "naturale"}


def _parole(nome: str) -> list[str]:
    words = re.findall(r"\w+", nome.casefold())
    if "parco" in words:
        return [word for word in words if word not in QUALIFICHE_PARCO]
    return words


def _gia_presente(luogo: str, stops: list[str]) -> tuple[str, bool] | None:
    words = _parole(luogo)
    for stop in stops:
        if stop.casefold() == luogo.casefold():
            return stop, True
    for stop in stops:
        if words and words == _parole(stop):
            return stop, False
    return None


def inserisci_tappa(stops: list[str], return_index: int | None, luogo: str, tratto: str, coordinate=_coordinate) -> dict:
    """Inserisce una tappa nel punto che aggiunge meno distanza, nel tratto indicato."""
    closed = len(stops) > 2 and stops[0].casefold() == stops[-1].casefold()
    existing = _gia_presente(luogo, stops[:-1] if closed else stops)
    if existing:
        name, exact = existing
        if exact:
            return {"errore": f"La tappa e' gia' presente come \"{name}\": non e' stata aggiunta."}
        return {
            "errore": f"La tappa potrebbe gia' essere presente come \"{name}\": non e' stata aggiunta. "
            "Se e' un luogo diverso, specifica nome e localita'."
        }
    if len(stops) >= 50:
        return {"errore": "Il percorso ha gia' il massimo di 50 tappe: nessuna tappa aggiunta."}
    if tratto == "ritorno" and return_index is None:
        return {"errore": "Non e' ancora stato indicato da quale tappa inizia il ritorno."}
    last = len(stops) - 1
    if return_index is None:
        positions = range(1, last + 1 if closed else last + 2)
    elif tratto == "andata":
        positions = range(1, return_index + 1)
    else:
        positions = range(return_index + 1, last + 1 if closed else last + 2)
    positions = list(positions)
    new_point = coordinate(luogo)
    points = [coordinate(stop) for stop in stops] if new_point else []
    position, extra, note = positions[-1], None, (
        "Non e' stato possibile localizzare tutte le tappe: nuova tappa inserita alla fine "
        "del tratto senza verifica geografica. Controlla l'ordine."
    )
    if new_point and all(points):
        def cost(i: int) -> float:
            if i > last:
                return _km(points[last], new_point)
            return _km(points[i - 1], new_point) + _km(new_point, points[i]) - _km(points[i - 1], points[i])
        position = min(positions, key=cost)
        note = "Ordine indicativo basato sulle distanze in linea d'aria, non sul percorso stradale."
        if position <= last:
            extra = round(cost(position))
            note += (
                f" Differenza geometrica stimata: circa {extra} km; "
                "non rappresenta la deviazione reale su strada. Verifica distanze e tempi del percorso."
            )
            if extra > DEVIAZIONE_ALTA_KM:
                note += " La differenza geometrica e' notevole."
        else:
            note += " La tappa prolunga il percorso: verifica distanze e tempi."
    new_stops = [*stops[:position], luogo, *stops[position:]]
    new_return = return_index + 1 if return_index is not None and position <= return_index else return_index
    return {"tappe": new_stops, "indice_ritorno": new_return, "deviazione_km": extra, "nota": note}


def crea_aggiungi_tappa(get_saved_stops):
    @tool("aggiungi_tappa", args_schema=AddStopInput)
    def aggiungi_tappa(luogo: str, tratto: str, mezzo: str | None = None) -> dict:
        """Aggiunge UNA tappa alle tappe salvate, nell'andata o nel ritorno.

        Sceglie una posizione indicativa usando distanze in linea d'aria, non su strada.
        Usalo quando l'utente chiede di aggiungere una tappa a un percorso gia' salvato.
        """
        stops, return_index = get_saved_stops()
        if len(stops) < 2:
            return {"errore": "Non trovo un percorso salvato da modificare. Indica le tappe del viaggio e il mezzo."}
        result = inserisci_tappa(stops, return_index, luogo, tratto)
        return {**result, "mezzo": mezzo} if "tappe" in result else result

    return aggiungi_tappa
