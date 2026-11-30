import os
import re
from html import escape
from typing import Literal, Optional
from urllib.parse import urlencode

from langchain_core.tools import tool
from pydantic import BaseModel, Field, field_validator
from serpapi import GoogleSearch


class Tappa(BaseModel):
    luogo: str = Field(
        min_length=1,
        max_length=200,
        description="Nome e localita' o indirizzo della tappa, sufficienti a identificarla.",
    )
    data_id: Optional[str] = Field(None, description="data_id fornito da cerca_luoghi, se disponibile.")
    place_id: Optional[str] = Field(None, description="place_id fornito da cerca_luoghi, se disponibile.")

    @field_validator("luogo", mode="before")
    @classmethod
    def strip_luogo(cls, value):
        return value.strip() if isinstance(value, str) else value


class RouteInput(BaseModel):
    tappe: list[Tappa] = Field(
        min_length=2,
        max_length=12,
        description="Tappe nell'ordine desiderato. Per piu' di 12 tappe usa gruppi con la tappa di confine in comune.",
    )
    mezzo: Literal["a_piedi", "auto", "bicicletta", "mezzi_pubblici"] = Field(
        description="Mezzo scelto dall'utente; se non e' noto chiedilo prima di calcolare."
    )


MODI = {
    "a_piedi": ("2", "walking"),
    "auto": ("0", "driving"),
    "bicicletta": ("1", "bicycling"),
    "mezzi_pubblici": ("3", "transit"),
}


def _maps_url(tappe: list[Tappa], travel_mode: str) -> str:
    params = {
        "api": "1",
        "origin": tappe[0].luogo,
        "destination": tappe[-1].luogo,
        "travelmode": travel_mode,
    }
    if tappe[0].place_id:
        params["origin_place_id"] = tappe[0].place_id
    if tappe[-1].place_id:
        params["destination_place_id"] = tappe[-1].place_id
    if len(tappe) > 2:
        params["waypoints"] = "|".join(tappa.luogo for tappa in tappe[1:-1])
        if all(tappa.place_id for tappa in tappe[1:-1]):
            params["waypoint_place_ids"] = "|".join(tappa.place_id for tappa in tappe[1:-1] if tappa.place_id)
    return "https://www.google.com/maps/dir/?" + urlencode(params)


def _maps_links(tappe: list[Tappa], travel_mode: str) -> list[dict]:
    links = []
    start = 0
    while start < len(tappe) - 1:
        # Transit waypoints may not be supported; mobile browsers allow at most three.
        end = min(start + (1 if travel_mode == "transit" else 4), len(tappe) - 1)
        url = _maps_url(tappe[start:end + 1], travel_mode)
        while len(url) > 2048 and end > start + 1:
            end -= 1
            url = _maps_url(tappe[start:end + 1], travel_mode)
        if len(url) > 2048:
            raise ValueError("Nomi delle tappe troppo lunghi per creare il link Maps.")
        links.append({"da": tappe[start].luogo, "a": tappe[end].luogo, "url": url})
        start = end
    return links


def _dettagli(direction: dict) -> list[dict]:
    trips = []
    for trip in direction.get("trips", []):
        if not isinstance(trip, dict):
            raise RuntimeError("Risposta del percorso non riconosciuta.")
        item = {
            key: trip[key]
            for key in ("travel_mode", "title", "formatted_distance", "formatted_duration", "start_stop", "end_stop")
            if trip.get(key) is not None
        }
        details = trip.get("details", [])
        if not isinstance(details, list) or not all(isinstance(detail, dict) for detail in details):
            raise RuntimeError("Risposta del percorso non riconosciuta.")
        item["indicazioni"] = [
            {key: detail[key] for key in ("title", "formatted_distance", "formatted_duration") if detail.get(key) is not None}
            for detail in details
        ]
        trips.append(item)
    return trips


def _markdown_text(value: str) -> str:
    text = " ".join(str(value).split())
    return re.sub(r"([\\`*_{}\[\]()#+.!>~-])", r"\\\1", escape(text, quote=False))


def formatta_percorsi(percorso: dict) -> str:
    """Mostra le tappe e i link prodotti dal calcolo, senza riscrittura dell'AI."""
    tratti = percorso["tratti"]
    if not tratti:
        raise ValueError("Il percorso non contiene tratte.")
    lines = [
        "### Percorso calcolato",
        f"Fonte: {_markdown_text(percorso['fonte'])}  ",
        f"Mezzo: {_markdown_text(percorso['mezzo'].replace('_', ' '))}",
        "",
        "**Tappe nell'ordine calcolato:**",
        f"1. {_markdown_text(tratti[0]['da'])}",
    ]
    for index, tratto in enumerate(tratti, start=2):
        if index > 2 and tratto["da"] != tratti[index - 3]["a"]:
            raise ValueError("Le tratte del percorso non sono consecutive.")
        lines.append(f"{index}. {_markdown_text(tratto['a'])}")
    lines.extend(["", "**Tragitti:**"])
    for tratto in tratti:
        lines.append(f"\n**{_markdown_text(tratto['da'])} → {_markdown_text(tratto['a'])}**")
        if tratto["stato"] == "nessun percorso trovato":
            lines.append("- Nessun percorso trovato per questo tratto.")
            continue
        if tratto["stato"] != "trovato":
            raise ValueError("Stato del percorso non riconosciuto.")
        distanza = tratto.get("formatted_distance")
        durata = tratto.get("formatted_duration")
        lines.append(f"- Distanza: {_markdown_text(distanza) if distanza else 'non disponibile'}")
        lines.append(f"- Tempo: {_markdown_text(durata) if durata else 'non disponibile'}")
    if not percorso["link_maps"]:
        raise ValueError("Il percorso non contiene link.")
    lines.extend(["", "**Link Google Maps:**"])
    for link in percorso["link_maps"]:
        lines.append(f"- [Vedi tragitto]({link['url']}): {_markdown_text(link['da'])} → {_markdown_text(link['a'])}")
    lines.extend(["", _markdown_text(percorso["nota"])])
    return "\n".join(lines)


@tool("calcola_percorso", args_schema=RouteInput)
def calcola_percorso(tappe: list[Tappa], mezzo: str) -> dict:
    """Calcola ogni tratto nell'ordine indicato usando Google Maps tramite SerpApi.

    Richiede il mezzo scelto dall'utente e consuma fino a una ricerca per tratto.
    Restituisce tempi indicativi, istruzioni disponibili e link per Google Maps.
    Non verifica orari di apertura, durata delle visite o fattibilita' complessiva.
    """
    api_mode, maps_mode = MODI[mezzo]
    links = _maps_links(tappe, maps_mode)
    tratti = []
    for partenza, arrivo in zip(tappe, tappe[1:]):
        params = {
            "api_key": os.getenv("SERPAPI_API_KEY"),
            "engine": "google_maps_directions",
            "hl": "it",
            "distance_unit": "0",
            "travel_mode": api_mode,
        }
        params["start_data_id" if partenza.data_id else "start_addr"] = partenza.data_id or partenza.luogo
        params["end_data_id" if arrivo.data_id else "end_addr"] = arrivo.data_id or arrivo.luogo
        search = GoogleSearch(params)
        search.timeout = 20
        response = search.get_dict()
        if response.get("error") == "Google hasn't returned any results for this query.":
            tratti.append({"da": partenza.luogo, "a": arrivo.luogo, "stato": "nessun percorso trovato"})
            continue
        if "error" in response:
            raise RuntimeError("Calcolo percorso non riuscito; i tragitti non sono stati verificati.")
        directions = response.get("directions")
        if not isinstance(directions, list):
            raise RuntimeError("Risposta del percorso non riconosciuta.")
        if not directions:
            tratti.append({"da": partenza.luogo, "a": arrivo.luogo, "stato": "nessun percorso trovato"})
            continue
        direction = directions[0]
        if not isinstance(direction, dict) or not isinstance(direction.get("trips", []), list):
            raise RuntimeError("Risposta del percorso non riconosciuta.")
        tratto = {
            "da": partenza.luogo,
            "a": arrivo.luogo,
            "stato": "trovato",
            "indicazioni": _dettagli(direction),
        }
        for field in ("formatted_distance", "formatted_duration"):
            if direction.get(field) is not None:
                tratto[field] = direction[field]
        tratti.append(tratto)

    return {
        "fonte": "Google Maps tramite SerpApi",
        "mezzo": mezzo,
        "tratti": tratti,
        "link_maps": links,
        "nota": "Tempi indicativi al momento della ricerca, non includono visite o attese; verificare orari e percorso.",
    }
