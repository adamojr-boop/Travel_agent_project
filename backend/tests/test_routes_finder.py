import unittest
from unittest.mock import patch
from urllib.parse import parse_qs, urlparse

from pydantic import ValidationError

from travel_agent_api.tools.routes_finder import calcola_percorso


def tappa(index):
    return {"luogo": f"Tappa {index}, Roma", "data_id": f"data-{index}", "place_id": f"place-{index}"}


def search_result():
    return {
        "directions": [{
            "formatted_distance": "1 km",
            "formatted_duration": "15 min",
            "trips": [{
                "title": "Cammina verso la piazza",
                "details": [{"title": "Svolta a sinistra", "formatted_distance": "100 m"}],
            }],
        }]
    }


class RoutesFinderTest(unittest.TestCase):
    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_outbound_and_return_links_preserve_order_and_connection(self, search):
        search.return_value.get_dict.return_value = search_result()
        result = calcola_percorso.invoke({
            "tappe": [tappa(i) for i in range(1, 7)],
            "mezzo": "a_piedi",
            "indice_ritorno": 2,
        })

        self.assertEqual(5, search.call_count)
        self.assertEqual("google_maps_directions", search.call_args_list[0].args[0]["engine"])
        self.assertEqual("data-1", search.call_args_list[0].args[0]["start_data_id"])
        self.assertEqual("data-2", search.call_args_list[0].args[0]["end_data_id"])
        self.assertEqual("2", search.call_args_list[0].args[0]["travel_mode"])
        self.assertEqual(20, search.return_value.timeout)
        self.assertEqual(5, len(result["tratti"]))
        self.assertEqual("15 min", result["tratti"][0]["formatted_duration"])
        self.assertEqual("Svolta a sinistra", result["tratti"][0]["indicazioni"][0]["indicazioni"][0]["title"])
        self.assertEqual(2, len(result["link_maps"]))
        first = parse_qs(urlparse(result["link_maps"][0]["url"]).query)
        second = parse_qs(urlparse(result["link_maps"][1]["url"]).query)
        self.assertEqual("Andata", result["link_maps"][0]["etichetta"])
        self.assertEqual("Ritorno", result["link_maps"][1]["etichetta"])
        self.assertEqual(["Tappa 1, Roma"], first["origin"])
        self.assertEqual(["Tappa 3, Roma"], first["destination"])
        self.assertEqual(["Tappa 2, Roma"], first["waypoints"])
        self.assertEqual(["Tappa 3, Roma"], second["origin"])
        self.assertEqual(["Tappa 4, Roma|Tappa 5, Roma"], second["waypoints"])
        self.assertEqual(["Tappa 6, Roma"], second["destination"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_unknown_return_point_and_long_routes_are_neutral_segments(self, search):
        search.return_value.get_dict.return_value = search_result()
        for count, expected in [(5, 1), (6, 2), (11, 3), (12, 3)]:
            with self.subTest(count=count):
                result = calcola_percorso.invoke({
                    "tappe": [tappa(i) for i in range(1, count + 1)],
                    "mezzo": "auto",
                })
                self.assertEqual(expected, len(result["link_maps"]))
                self.assertEqual(f"Tappa {count}, Roma", result["link_maps"][-1]["a"])
                self.assertTrue(all("etichetta" not in link for link in result["link_maps"]))
                if expected > 1:
                    self.assertEqual(result["link_maps"][0]["a"], result["link_maps"][1]["da"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_transit_links_are_per_leg_and_no_route_is_explicit(self, search):
        search.return_value.get_dict.side_effect = [search_result(), {"directions": []}]
        result = calcola_percorso.invoke({
            "tappe": [{"luogo": "A, Roma"}, {"luogo": "B, Roma"}, {"luogo": "C, Roma"}],
            "mezzo": "mezzi_pubblici",
        })
        self.assertEqual("3", search.call_args_list[0].args[0]["travel_mode"])
        self.assertEqual("A, Roma", search.call_args_list[0].args[0]["start_addr"])
        self.assertEqual("nessun percorso trovato", result["tratti"][1]["stato"])
        self.assertEqual(2, len(result["link_maps"]))
        for link in result["link_maps"]:
            params = parse_qs(urlparse(link["url"]).query)
            self.assertEqual(["transit"], params["travelmode"])
            self.assertNotIn("waypoints", params)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_provider_error_stops_additional_searches_and_hides_details(self, search):
        search.return_value.get_dict.side_effect = [
            search_result(),
            {"error": "segreto"},
        ]
        with self.assertRaises(RuntimeError) as raised:
            calcola_percorso.invoke({"tappe": [tappa(i) for i in range(1, 5)], "mezzo": "auto"})
        self.assertNotIn("segreto", str(raised.exception))
        self.assertEqual(2, search.call_count)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_long_links_are_split_without_losing_stops(self, search):
        search.return_value.get_dict.return_value = search_result()
        tappe = [{"luogo": str(i) + "é" * 100} for i in range(4)]
        result = calcola_percorso.invoke({"tappe": tappe, "mezzo": "a_piedi"})
        self.assertEqual(2, len(result["link_maps"]))
        self.assertTrue(all(len(link["url"]) <= 2048 for link in result["link_maps"]))
        self.assertEqual(tappe[0]["luogo"], result["link_maps"][0]["da"])
        self.assertEqual(result["link_maps"][0]["a"], result["link_maps"][1]["da"])
        self.assertEqual(tappe[-1]["luogo"], result["link_maps"][1]["a"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_no_results_error_is_distinct_from_provider_failure(self, search):
        search.return_value.get_dict.return_value = {
            "error": "Google hasn't returned any results for this query."
        }
        result = calcola_percorso.invoke({"tappe": [tappa(1), tappa(2)], "mezzo": "auto"})
        self.assertEqual("nessun percorso trovato", result["tratti"][0]["stato"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_invalid_input_and_unknown_response_do_not_look_like_routes(self, search):
        for data in (
            {"tappe": [tappa(1)], "mezzo": "a_piedi"},
            {"tappe": [tappa(1), tappa(2)]},
            {"tappe": [tappa(1), {"luogo": " "}], "mezzo": "a_piedi"},
            {"tappe": [tappa(1), tappa(2), tappa(3)], "mezzo": "auto", "indice_ritorno": 0},
            {"tappe": [tappa(1), tappa(2), tappa(3)], "mezzo": "auto", "indice_ritorno": 2},
        ):
            with self.subTest(data=data), self.assertRaises(ValidationError):
                calcola_percorso.invoke(data)
        search.assert_not_called()
        search.return_value.get_dict.return_value = {"unexpected": True}
        with self.assertRaises(RuntimeError):
            calcola_percorso.invoke({"tappe": [tappa(1), tappa(2)], "mezzo": "bicicletta"})


if __name__ == "__main__":
    unittest.main()
