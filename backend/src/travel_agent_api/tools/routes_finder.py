import os
import re
from typing import Literal, Optional
from urllib.parse import urlencode

from langchain_core.tools import tool
from pydantic import BaseModel, Field, field_validator, model_validator
from serpapi import GoogleSearch
from travel_agent_api.services.usage import serp_result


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
    indice_ritorno: Optional[int] = Field(
        default=None,
        description="Indice a partire da zero della tappa in cui inizia il ritorno, solo se noto.",
    )

    @model_validator(mode="before")
    @classmethod
    def close_loop_on_last_stop(cls, data):
        # Un ritorno dall'ultima tappa significa tornare alla partenza.
        if isinstance(data, dict) and isinstance(data.get("tappe"), list):
            tappe, point = data["tappe"], data.get("indice_ritorno")
            if len(tappe) >= 2 and isinstance(point, int) and point == len(tappe) - 1:
                data = {**data, "tappe": [*tappe, tappe[0]]}
        return data

    @model_validator(mode="after")
    def validate_return_point(self):
        if self.indice_ritorno is not None and not 0 < self.indice_ritorno < len(self.tappe) - 1:
            raise ValueError("Il punto di ritorno deve essere una tappa intermedia.")
        return self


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


def _maps_links(tappe: list[Tappa], travel_mode: str, max_legs: int) -> list[dict]:
    links = []
    start = 0
    while start < len(tappe) - 1:
        end = min(start + max_legs, len(tappe) - 1)
        url = _maps_url(tappe[start:end + 1], travel_mode)
        while len(url) > 2048 and end > start + 1:
            end -= 1
            url = _maps_url(tappe[start:end + 1], travel_mode)
        if len(url) > 2048:
            raise ValueError("Nomi delle tappe troppo lunghi per creare il link Maps.")
        links.append({"da": tappe[start].luogo, "a": tappe[end].luogo, "url": url})
        start = end
    return links


def _route_links(tappe: list[Tappa], mezzo: str, indice_ritorno: Optional[int]) -> list[dict]:
    maps_mode = MODI[mezzo][1]
    max_legs = 1 if maps_mode == "transit" else 4
    if indice_ritorno is None:
        return _maps_links(tappe, maps_mode, max_legs)

    links = []
    for label, stops in (
        ("Andata", tappe[:indice_ritorno + 1]),
        ("Ritorno", tappe[indice_ritorno:]),
    ):
        section = _maps_links(stops, maps_mode, max_legs)
        for index, link in enumerate(section, start=1):
            link["etichetta"] = label if len(section) == 1 else f"{label} - tratto {index}"
        links.extend(section)
    return links


def link_tappe_salvate(tappe: list[str], mezzo: str, indice_ritorno: int) -> list[dict]:
    """Genera link per le tappe salvate senza ricalcolare i tragitti."""
    if mezzo not in MODI or not 0 < indice_ritorno < len(tappe) - 1:
        raise ValueError("Mezzo o punto di ritorno non validi.")
    return _route_links([Tappa(luogo=luogo) for luogo in tappe], mezzo, indice_ritorno)


def applica_punto_ritorno(percorso: dict, indice_ritorno: int | None) -> dict:
    """Ricostruisce solo i link, conservando i dati e gli identificativi calcolati."""
    tappe = percorso.get("tappe")
    if tappe is None:
        tratti = percorso["tratti"]
        tappe = [{"luogo": tratti[0]["da"]}] + [{"luogo": tratto["a"]} for tratto in tratti]
    args = RouteInput.model_validate({
        "tappe": tappe, "mezzo": percorso["mezzo"], "indice_ritorno": indice_ritorno,
    })
    return {
        **percorso,
        "indice_ritorno": indice_ritorno,
        "link_maps": _route_links(args.tappe, args.mezzo, indice_ritorno),
    }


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
    return re.sub(r"([\\`*_{}\[\]()#+.!>~-])", r"\\\1", text)


def formatta_link_maps(links: list[dict]) -> str:
    if not links:
        raise ValueError("Il percorso non contiene link.")
    lines = ["**Link Google Maps:**"]
    for index, link in enumerate(links, start=1):
        label = link.get("etichetta") or ("Vedi tragitto" if len(links) == 1 else f"Tratto {index}")
        lines.append(f"- [{label}]({link['url']}): {_markdown_text(link['da'])} → {_markdown_text(link['a'])}")
    if len(links) > 1:
        lines.append("Apri i link nell'ordine indicato, proseguendo dal punto in comune.")
    return "\n".join(lines)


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
    lines.extend(["", formatta_link_maps(percorso["link_maps"])])
    lines.extend(["", _markdown_text(percorso["nota"])])
    return "\n".join(lines)


def _risolvi_data_id(luogo: str) -> Optional[str]:
    """Cerca il luogo su Google Maps e restituisce il data_id del primo risultato, se c'e'."""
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
    data_id = first.get("data_id")
    return data_id if isinstance(data_id, str) and data_id else None


@tool("calcola_percorso", args_schema=RouteInput)
def calcola_percorso(tappe: list[Tappa], mezzo: str, indice_ritorno: Optional[int] = None) -> dict:
    """Calcola ogni tratto nell'ordine indicato usando Google Maps tramite SerpApi.

    Richiede il mezzo scelto dall'utente e consuma fino a una ricerca per tratto.
    Restituisce tempi indicativi, istruzioni disponibili e link per Google Maps.
    Non verifica orari di apertura, durata delle visite o fattibilita' complessiva.
    """
    api_mode, _ = MODI[mezzo]
    links = _route_links(tappe, mezzo, indice_ritorno)
    tratti = []
    risolti: dict[str, Optional[str]] = {}

    def richiedi(partenza_id, arrivo_id, partenza, arrivo):
        params = {
            "api_key": os.getenv("SERPAPI_API_KEY"),
            "engine": "google_maps_directions",
            "hl": "it",
            "distance_unit": "0",
            "travel_mode": api_mode,
        }
        params["start_data_id" if partenza_id else "start_addr"] = partenza_id or partenza.luogo
        params["end_data_id" if arrivo_id else "end_addr"] = arrivo_id or arrivo.luogo
        search = GoogleSearch(params)
        search.timeout = 20
        return serp_result(search)

    def senza_risultati(response):
        return (
            response.get("error") == "Google hasn't returned any results for this query."
            or (isinstance(response.get("directions"), list) and not response["directions"])
        )

    for partenza, arrivo in zip(tappe, tappe[1:]):
        response = richiedi(partenza.data_id, arrivo.data_id, partenza, arrivo)
        if senza_risultati(response) and not (partenza.data_id and arrivo.data_id):
            # Parchi e aree estese spesso non sono risolti dal solo nome: si cerca un punto preciso.
            ids = [
                tappa.data_id or risolti.setdefault(tappa.luogo, _risolvi_data_id(tappa.luogo))
                for tappa in (partenza, arrivo)
            ]
            if ids[0] and ids[1]:
                response = richiedi(ids[0], ids[1], partenza, arrivo)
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
        "tappe": [tappa.model_dump() for tappa in tappe],
        "indice_ritorno": indice_ritorno,
        "tratti": tratti,
        "link_maps": links,
        "nota": "Tempi indicativi al momento della ricerca, non includono visite o attese; verificare orari e percorso.",
    }
