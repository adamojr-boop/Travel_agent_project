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
    def test_ampersand_is_not_html_escaped_in_route_card(self):
        from travel_agent_api.tools.routes_finder import formatta_percorsi

        card = formatta_percorsi({
            "fonte": "Google Maps", "mezzo": "auto", "nota": "n",
            "tratti": [{"da": "Roma", "a": "B&B Casa", "stato": "nessun percorso trovato"}],
            "link_maps": [{"da": "Roma", "a": "B&B Casa", "url": "https://maps.example/x"}],
        })

        self.assertIn("B&B Casa", card)
        self.assertNotIn("&amp;", card)

    @patch("travel_agent_api.tools.stop_order.GoogleSearch")
    def test_stops_are_ordered_geographically_keeping_the_start(self, search):
        points = {"Roma": (41.9, 12.5), "Lecce": (40.35, 18.17), "Foggia": (41.46, 15.54), "Bari": (41.12, 16.87)}
        search.side_effect = lambda params: type("S", (), {
            "timeout": 0,
            "get_dict": lambda self: {"local_results": [{"gps_coordinates": dict(zip(
                ("latitude", "longitude"), points[params["q"]]))}]},
        })()
        from travel_agent_api.tools.stop_order import ordina_tappe

        result = ordina_tappe.invoke({"tappe": ["Roma", "Lecce", "Foggia", "Bari"]})

        self.assertEqual(["Roma", "Foggia", "Bari", "Lecce"], result["tappe"])
        self.assertTrue(result["riordinate"])

    @patch("travel_agent_api.tools.stop_order.GoogleSearch")
    def test_unlocatable_stops_keep_original_order(self, search):
        search.return_value.get_dict.return_value = {}
        from travel_agent_api.tools.stop_order import ordina_tappe

        result = ordina_tappe.invoke({"tappe": ["Roma", "B", "A"]})

        self.assertEqual(["Roma", "B", "A"], result["tappe"])
        self.assertFalse(result["riordinate"])

    def test_added_stop_goes_in_geographic_position_of_the_right_leg(self):
        from travel_agent_api.tools.stop_order import inserisci_tappa

        points = {
            "Roma": (41.9, 12.5), "Gargano": (41.8, 15.9), "Ugento": (39.9, 18.15),
            "Ostuni": (40.8, 17.6), "Pollino": (39.9, 16.3),
        }
        stops = ["Roma", "Gargano", "Ugento", "Roma"]

        outbound = inserisci_tappa(stops, 2, "Ostuni", "andata", points.get)
        self.assertEqual(["Roma", "Gargano", "Ostuni", "Ugento", "Roma"], outbound["tappe"])
        self.assertEqual(3, outbound["indice_ritorno"])

        back = inserisci_tappa(stops, 2, "Pollino", "ritorno", points.get)
        self.assertEqual(["Roma", "Gargano", "Ugento", "Pollino", "Roma"], back["tappe"])
        self.assertEqual(2, back["indice_ritorno"])

        self.assertIn("errore", inserisci_tappa(stops, 2, "Gargano", "andata", points.get))
        self.assertIn("errore", inserisci_tappa(["Roma", "Parco Nazionale del Gargano", "Roma"], 1, "Parco del Gargano", "andata", points.get))
        self.assertIn("errore", inserisci_tappa(["Roma", "Gargano"], None, "Pollino", "ritorno", points.get))

    def test_nearby_or_similarly_named_places_are_not_treated_as_duplicates(self):
        from travel_agent_api.tools.stop_order import inserisci_tappa

        points = {
            "Roma": (41.9, 12.5),
            "Parco del Gargano": (41.8, 15.9),
            "B&B Gargano": (41.8001, 15.9001),
            "Roma Termini": (41.901, 12.501),
        }
        stops = ["Roma", "Parco del Gargano", "Roma"]
        for place in ("B&B Gargano", "Roma Termini"):
            with self.subTest(place=place):
                result = inserisci_tappa(stops, 1, place, "andata", points.get)
                self.assertIn(place, result["tappe"])

    def test_geographic_estimate_is_not_presented_as_road_detour(self):
        from travel_agent_api.tools.stop_order import inserisci_tappa

        points = {"Roma": (41.9, 12.5), "Ugento": (39.9, 18.15), "Pollino": (39.9, 16.3)}
        result = inserisci_tappa(["Roma", "Ugento", "Roma"], 1, "Pollino", "ritorno", points.get)
        self.assertIn("linea d'aria", result["nota"])
        self.assertIn("non", result["nota"])
        self.assertIn("stradale", result["nota"])

    def test_similar_park_names_are_reported_as_possible_duplicates(self):
        from travel_agent_api.tools.stop_order import inserisci_tappa

        result = inserisci_tappa(["Roma", "Parco del Gargano", "Roma"], 1,
                                 "Parco Nazionale del Gargano", "andata")
        self.assertIn("potrebbe", result["errore"])
        self.assertIn("Parco del Gargano", result["errore"])
        self.assertNotIn("tappe", result)

    def test_appending_to_an_open_route_does_not_claim_a_detour(self):
        from travel_agent_api.tools.stop_order import inserisci_tappa

        points = {"Roma": (41.9, 12.5), "Bari": (41.1, 16.9), "Lecce": (40.4, 18.2)}
        result = inserisci_tappa(["Roma", "Bari"], None, "Lecce", "andata", points.get)
        self.assertEqual(["Roma", "Bari", "Lecce"], result["tappe"])
        self.assertIsNone(result["deviazione_km"])
        self.assertIn("prolunga", result["nota"])

    def test_links_for_many_saved_stops_preserve_all_segments_and_transport(self):
        from travel_agent_api.tools.routes_finder import link_tappe_salvate

        stops = [f"Tappa {index}" for index in range(15)]
        links = link_tappe_salvate(stops, "mezzi_pubblici", 8)
        self.assertEqual(14, len(links))
        self.assertEqual(stops, [links[0]["da"]] + [link["a"] for link in links])
        self.assertTrue(all(parse_qs(urlparse(link["url"]).query)["travelmode"] == ["transit"] for link in links))
        self.assertTrue(all(link["etichetta"].startswith("Andata") for link in links[:8]))
        self.assertTrue(all(link["etichetta"].startswith("Ritorno") for link in links[8:]))

    def test_maximum_stops_are_reported_before_geocoding(self):
        from travel_agent_api.tools.stop_order import inserisci_tappa

        stops = [f"Tappa {index}" for index in range(50)]
        result = inserisci_tappa(stops, None, "Nuovo luogo", "andata",
                                 lambda _: self.fail("Unexpected geocoding"))
        self.assertIn("50 tappe", result["errore"])

    def test_return_from_last_stop_goes_back_to_start(self):
        from travel_agent_api.tools.stop_proposal import aggiorna_tappe

        duplicated = aggiorna_tappe.invoke({
            "tappe": ["Roma", "A", "B", "C", "A", "B", "Roma"], "indice_ritorno": 3,
        })
        self.assertEqual(["Roma", "A", "B", "C", "Roma"], duplicated["tappe"])
        self.assertEqual(3, duplicated["indice_ritorno"])

        result = aggiorna_tappe.invoke({"tappe": ["Roma", "Bari", "Lecce"], "indice_ritorno": 2})

        self.assertEqual(["Roma", "Bari", "Lecce", "Roma"], result["tappe"])
        self.assertEqual(2, result["indice_ritorno"])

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
    def test_missing_leg_is_retried_with_resolved_place_ids(self, search):
        search.return_value.get_dict.side_effect = [
            {"error": "Google hasn't returned any results for this query."},
            {"local_results": [{"data_id": "id-parco"}]},
            {"local_results": [{"data_id": "id-roma"}]},
            search_result(),
        ]
        result = calcola_percorso.invoke({
            "tappe": [{"luogo": "Parco X"}, {"luogo": "Roma"}], "mezzo": "auto",
        })
        self.assertEqual("trovato", result["tratti"][0]["stato"])
        retry = search.call_args_list[3].args[0]
        self.assertEqual(("id-parco", "id-roma"), (retry["start_data_id"], retry["end_data_id"]))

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
            {"tappe": [tappa(1), tappa(2), tappa(3)], "mezzo": "auto", "indice_ritorno": 3},
        ):
            with self.subTest(data=data), self.assertRaises(ValidationError):
                calcola_percorso.invoke(data)
        search.assert_not_called()
        search.return_value.get_dict.return_value = {"unexpected": True}
        with self.assertRaises(RuntimeError):
            calcola_percorso.invoke({"tappe": [tappa(1), tappa(2)], "mezzo": "bicicletta"})


if __name__ == "__main__":
    unittest.main()
