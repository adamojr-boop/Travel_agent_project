import os
import re
from urllib.parse import urlencode

from langchain_core.tools import tool
from pydantic import BaseModel, Field, field_validator
from serpapi import GoogleSearch
from travel_agent_api.services.usage import serp_result


class PlacesInput(BaseModel):
    query: str = Field(
        min_length=1,
        max_length=200,
        description="Ricerca di luoghi e zona, ad esempio 'ristoranti vicino a Roma Termini'. Non includere dati personali.",
    )

    @field_validator("query", mode="before")
    @classmethod
    def strip_query(cls, value):
        return value.strip() if isinstance(value, str) else value


PET_PATTERN = re.compile(r"\b(pets?|dogs?|animali|cani|cane)\b", re.IGNORECASE)
NO_PET_PATTERN = re.compile(r"\b(no pets?|pets? not allowed|non ammess\w*|vietat\w*|no dogs?)\b", re.IGNORECASE)


def _testi(value):
    if isinstance(value, str):
        yield value
    elif isinstance(value, dict):
        for item in value.values():
            yield from _testi(item)
    elif isinstance(value, list):
        for item in value:
            yield from _testi(item)


def _stato_animali(place: dict) -> str:
    """Indica se i dati del luogo parlano di animali; senza menzioni non e' verificato."""
    text = " ".join(
        t for key in ("description", "extensions", "amenities", "service_options", "snippet")
        for t in _testi(place.get(key))
    )
    if not PET_PATTERN.search(text):
        return "non verificato"
    return "possibili restrizioni" if NO_PET_PATTERN.search(text) else "menzionati nei dati"


@tool("cerca_luoghi", args_schema=PlacesInput)
def cerca_luoghi(query: str) -> dict:
    """Cerca luoghi, ristoranti e attrazioni su Google Maps tramite SerpApi.

    Usa una ricerca pertinente alla destinazione o al luogo richiesto. I risultati
    possono essere incompleti o non vicini; orari e altre informazioni vanno verificati.
    """
    search = GoogleSearch({
        "api_key": os.getenv("SERPAPI_API_KEY"),
        "engine": "google_maps",
        "type": "search",
        "hl": "it",
        "q": query,
    })
    search.timeout = 20
    response = serp_result(search)
    if response.get("error") == "Google hasn't returned any results for this query.":
        return {"fonte": "Google Maps tramite SerpApi", "risultati": []}
    if "error" in response:
        raise RuntimeError("Ricerca luoghi non riuscita.")

    if "local_results" in response:
        places = response["local_results"]
    elif "place_results" in response:
        places = [response["place_results"]]
    else:
        raise RuntimeError("Risposta della ricerca luoghi non riconosciuta.")
    if not isinstance(places, list) or not all(
        isinstance(place, dict) and isinstance(place.get("title"), str) and place["title"].strip()
        for place in places
    ):
        raise RuntimeError("Risposta della ricerca luoghi non riconosciuta.")

    fields = ("title", "address", "type", "rating", "reviews", "price", "hours", "website", "gps_coordinates", "place_id", "data_id")
    results = []
    for place in places:
        result = {field: place[field] for field in fields if place.get(field) is not None}
        result["animali"] = _stato_animali(place)
        if isinstance(place.get("title"), str) and isinstance(place.get("place_id"), str):
            params = urlencode({"api": 1, "query": place["title"], "query_place_id": place["place_id"]})
            result["maps_url"] = f"https://www.google.com/maps/search/?{params}"
        results.append(result)

    return {"fonte": "Google Maps tramite SerpApi", "risultati": results}
