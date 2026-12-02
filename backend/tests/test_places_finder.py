import unittest
from unittest.mock import patch
from urllib.parse import parse_qs, urlparse

from pydantic import ValidationError

from travel_agent_api.tools.places_finder import cerca_luoghi


class PlacesFinderTest(unittest.TestCase):
    @patch("travel_agent_api.tools.places_finder.GoogleSearch")
    def test_search_returns_useful_results_without_private_response_metadata(self, search):
        search.return_value.get_dict.return_value = {
            "search_metadata": {"private": "do-not-return"},
            "local_results": [{
                "title": "Ristorante Roma",
                "place_id": "id-123",
                "data_id": "0x123:0x456",
                "address": "Roma",
                "rating": 4.5,
                "hours": "09:00-20:00",
                "unknown": "do-not-return",
            }],
        }

        result = cerca_luoghi.invoke({"query": "  ristoranti Roma  "})

        params = search.call_args.args[0]
        self.assertEqual("google_maps", params["engine"])
        self.assertEqual("search", params["type"])
        self.assertEqual("ristoranti Roma", params["q"])
        self.assertEqual(20, search.return_value.timeout)
        self.assertEqual("Google Maps tramite SerpApi", result["fonte"])
        place = result["risultati"][0]
        self.assertEqual("Roma", place["address"])
        self.assertEqual(4.5, place["rating"])
        self.assertEqual("id-123", place["place_id"])
        self.assertEqual("0x123:0x456", place["data_id"])
        self.assertNotIn("unknown", place)
        self.assertNotIn("search_metadata", result)
        url = urlparse(place["maps_url"])
        self.assertEqual("www.google.com", url.netloc)
        self.assertEqual(["id-123"], parse_qs(url.query)["query_place_id"])

    @patch("travel_agent_api.tools.places_finder.GoogleSearch")
    def test_exact_place_and_no_results_are_handled(self, search):
        search.return_value.get_dict.return_value = {"place_results": {"title": "Museo"}}
        result = cerca_luoghi.invoke({"query": "Museo Roma"})
        self.assertEqual([{"title": "Museo", "animali": "non verificato"}], result["risultati"])

        for response in (
            {"local_results": []},
            {"error": "Google hasn't returned any results for this query."},
        ):
            search.return_value.get_dict.return_value = response
            self.assertEqual([], cerca_luoghi.invoke({"query": "Museo Roma"})["risultati"])

    @patch("travel_agent_api.tools.places_finder.GoogleSearch")
    def test_pet_status_is_verified_only_from_result_data(self, search):
        search.return_value.get_dict.return_value = {"local_results": [
            {"title": "A", "description": "B&B accogliente"},
            {"title": "B", "extensions": [{"pets": ["Animali ammessi"]}]},
            {"title": "C", "description": "No pets allowed"},
        ]}

        statuses = [p["animali"] for p in cerca_luoghi.invoke({"query": "B&B pet friendly"})["risultati"]]

        self.assertEqual(["non verificato", "menzionati nei dati", "possibili restrizioni"], statuses)

    @patch("travel_agent_api.tools.places_finder.GoogleSearch")
    def test_errors_and_invalid_responses_are_not_reported_as_empty_results(self, search):
        for response in (
            {"error": "private provider error"},
            {"unexpected": "response"},
            {"local_results": [{"address": "Roma"}]},
            {"local_results": None},
        ):
            search.return_value.get_dict.return_value = response
            with self.subTest(response=response), self.assertRaises(RuntimeError) as raised:
                cerca_luoghi.invoke({"query": "Museo Roma"})
            self.assertNotIn("private provider error", str(raised.exception))

    @patch("travel_agent_api.tools.places_finder.GoogleSearch")
    def test_empty_query_is_rejected_without_search(self, search):
        with self.assertRaises(ValidationError):
            cerca_luoghi.invoke({"query": "   "})
        search.assert_not_called()


if __name__ == "__main__":
    unittest.main()
