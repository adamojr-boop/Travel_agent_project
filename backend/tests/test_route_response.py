import json
import unittest
from unittest.mock import patch
from urllib.parse import parse_qs, urlparse

from langchain_core.language_models.fake_chat_models import FakeMessagesListChatModel
from langchain_core.messages import AIMessage, ToolMessage
from langgraph.prebuilt import create_react_agent

from travel_agent_api.services.agent_service import Agent
from travel_agent_api.tools.itinerari_tool import prepara_proposta_itinerario
from travel_agent_api.tools.places_finder import cerca_luoghi
from travel_agent_api.tools.routes_finder import calcola_percorso
from travel_agent_api.tools.stop_proposal import aggiorna_tappe


class FakeModel(FakeMessagesListChatModel):
    def bind_tools(self, tools, **kwargs):
        return self


class RouteResponseTest(unittest.TestCase):
    def make_agent(self):
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            return Agent("identity")

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_professional_route_preserves_detailed_proposal_and_verified_link(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": "Roma"}, {"luogo": "Firenze"}], "mezzo": "auto",
        })
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            agent = Agent("identity", "professionale")
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
            (AIMessage(content="Day 1: Private Guide Service for 20 guests. "
                               "[Percorso inventato](https://www.google.com/maps/dir/?inventato=1)"),
             {"langgraph_node": "agent"}),
        ])
        answer = list(agent.stream([{"type": "human", "content": "Prepara itinerario e percorso per il gruppo"}]))[-1]["content"]
        self.assertIn("Private Guide Service for 20 guests", answer)
        self.assertIn("[Vedi tragitto]", answer)
        self.assertNotIn("inventato=1", answer)
        agent.model.invoke.assert_not_called()

    def test_personal_and_professional_modes_use_separate_write_tools(self):
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            personal = Agent("identity", "privato")
            professional = Agent("identity", "professionale")
        personal_tools = {tool.name for tool in personal.tools}
        professional_tools = {tool.name for tool in professional.tools}
        self.assertIn("aggiorna_tappe", personal_tools)
        self.assertNotIn("prepara_proposta_itinerario", personal_tools)
        for name in ("cerca_fornitori", "cerca_itinerari", "leggi_itinerario"):
            self.assertNotIn(name, personal_tools)
            self.assertIn(name, professional_tools)
        self.assertNotIn("salva_bozza_itinerario", professional_tools)
        self.assertIn("prepara_proposta_itinerario", professional_tools)
        self.assertNotIn("aggiorna_tappe", professional_tools)
        self.assertIn("calcola_percorso", professional_tools)

    def test_add_stop_tool_warns_of_similar_stop_without_changing_saved_stops(self):
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "aggiungi_tappa",
                "args": {"luogo": "Parco Nazionale del Gargano", "tratto": "andata", "mezzo": "auto"},
                "id": "add-1", "type": "tool_call",
            }]),
            AIMessage(content="Non aggiunta."),
        ])
        agent = self.make_agent()
        agent.agent_executor = create_react_agent(model, agent.tools)
        events = list(agent.stream(
            [{"type": "human", "content": "Aggiungi il Parco Nazionale del Gargano"}],
            ["Roma", "Parco del Gargano", "Roma"], 1,
        ))
        self.assertNotIn("stops_update", [event["type"] for event in events])
        self.assertIn("potrebbe", events[-1]["content"])
        self.assertIn("Parco del Gargano", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_single_initial_private_route_is_saved_with_return_point(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = ["Roma", "Vieste", "Roma"]
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 1,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Scegli tu per me"}]))
        self.assertIn({"type": "stops_update", "tappe": stops, "indice_ritorno": 1}, events)
        self.assertIn("tappe", events[-1]["content"].lower())

        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        self.assertIn("Percorso calcolato", agent.run([{"type": "human", "content": "Scegli tu per me"}]))

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_simple_round_trip_without_return_index_is_saved_and_shows_two_links(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in ["Roma", "Vieste", "Roma"]], "mezzo": "auto",
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Roma Vieste Roma, in auto"}]))
        self.assertIn({"type": "stops_update", "tappe": ["Roma", "Vieste", "Roma"], "indice_ritorno": 1}, events)
        card = events[-1]["content"]
        outward = parse_qs(urlparse(card.split("[Andata](", 1)[1].split(")", 1)[0]).query)
        back = parse_qs(urlparse(card.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Roma"], outward["origin"])
        self.assertEqual(["Vieste"], outward["destination"])
        self.assertEqual(["Vieste"], back["origin"])
        self.assertEqual(["Roma"], back["destination"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_return_is_not_guessed_when_round_trip_has_multiple_intermediate_stops(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = ["Roma", "Vieste", "Peschici", "Roma"]
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto",
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Calcola il percorso"}]))
        self.assertIn({"type": "stops_update", "tappe": stops, "indice_ritorno": None}, events)
        self.assertNotIn("[Ritorno]", events[-1]["content"])
        self.assertIn("Dove inizia il ritorno?", events[-1]["content"])
        self.assertIn("Vieste", events[-1]["content"])
        self.assertIn("Peschici", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_new_complex_round_trip_requires_confirmation_even_if_model_guesses(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = ["Roma", "Vieste", "Peschici", "Roma"]
        agent = self.make_agent()
        for tool in ("calcola_percorso", "aggiorna_tappe"):
            with self.subTest(tool=tool):
                if tool == "calcola_percorso":
                    result = calcola_percorso.invoke({
                        "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 2,
                    })
                else:
                    result = {"tappe": stops, "mezzo": "auto", "indice_ritorno": 2}
                agent.agent_executor.stream.return_value = iter([
                    (ToolMessage(content=json.dumps(result), name=tool, tool_call_id="1"),
                     {"langgraph_node": "tools"}),
                ])
                events = list(agent.stream([{"type": "human", "content": "Vieste e ritorno, scegli tu le tappe"}]))
                self.assertIn({"type": "stops_update", "tappe": stops, "indice_ritorno": None}, events)
                self.assertIn("Dove inizia il ritorno?", events[-1]["content"])
                self.assertNotIn("[Andata]", events[-1]["content"])
                self.assertNotIn("[Ritorno]", events[-1]["content"])

    def test_return_confirmation_saves_explicit_choice_without_model_or_api_call(self):
        agent = self.make_agent()
        stops = ["Roma", "Vieste", "Peschici", "Roma"]
        for answer, expected in (
            ("Vieste", 1), ("Vieste, grazie!", 1), ("opzione 2", 2), ("il ritorno parte da Peschici", 2)
        ):
            with self.subTest(answer=answer):
                events = list(agent.stream([
                    {"type": "ai", "content": "Dove inizia il ritorno?\n1. Vieste\n2. Peschici"},
                    {"type": "human", "content": answer},
                ], stops))
                self.assertIn({"type": "return_point", "indice_ritorno": expected}, events)
                self.assertIn("confermato", events[-1]["content"])
        agent.agent_executor.stream.assert_not_called()

    def test_ambiguous_return_confirmation_does_not_select_an_option(self):
        agent = self.make_agent()
        events = list(agent.stream([
            {"type": "ai", "content": "Dove inizia il ritorno?\n1. Vieste\n2. Peschici"},
            {"type": "human", "content": "Non Vieste, forse Peschici"},
        ], ["Roma", "Vieste", "Peschici", "Roma"]))
        self.assertNotIn("return_point", [event["type"] for event in events])
        self.assertIn("Dove inizia il ritorno?", events[-1]["content"])
        agent.agent_executor.stream.assert_not_called()

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_confirmed_return_point_is_not_replaced_by_a_new_model_guess(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = ["Roma", "Vieste", "Peschici", "Roma"]
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 2,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Calcola il ritorno"}], stops, 1))
        back = parse_qs(urlparse(events[-1]["content"].split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Vieste"], back["origin"])
        self.assertNotIn("return_point", [event["type"] for event in events])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_return_choice_immediately_produces_updated_links(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = ["Roma", "Vieste", "Peschici", "Roma"]
        guessed = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 2,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(guessed), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        first = list(agent.stream([{"type": "human", "content": "Calcola Roma Vieste Peschici Roma"}]))
        saved = next(event for event in first if event["type"] == "stops_update")
        search.reset_mock()
        selected = list(agent.stream([
            {"type": "ai", "content": first[-1]["content"]}, {"type": "human", "content": "1"},
        ], saved["tappe"], saved["indice_ritorno"]))
        self.assertIn({"type": "return_point", "indice_ritorno": 1}, selected)
        search.assert_not_called()
        card = selected[-1]["content"]
        outward = parse_qs(urlparse(card.split("[Andata](", 1)[1].split(")", 1)[0]).query)
        back = parse_qs(urlparse(card.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Vieste"], outward["destination"])
        self.assertEqual(["Vieste"], back["origin"])
        self.assertEqual(["Peschici"], back["waypoints"])
        self.assertEqual(["driving"], back["travelmode"])

    def test_return_choice_without_verified_transport_asks_for_transport(self):
        agent = self.make_agent()
        events = list(agent.stream([
            {"type": "ai", "content": "Dove inizia il ritorno?\n1. Vieste\n2. Peschici"},
            {"type": "human", "content": "Vieste"},
        ], ["Roma", "Vieste", "Peschici", "Roma"]))
        self.assertIn({"type": "return_point", "indice_ritorno": 1}, events)
        self.assertIn("mezzo", events[-1]["content"].lower())
        self.assertNotIn("google.com/maps", events[-1]["content"])

    def test_return_links_are_created_after_user_provides_missing_transport(self):
        agent = self.make_agent()
        stops = ["Roma", "Vieste", "Peschici", "Roma"]
        events = list(agent.stream([
            {"type": "ai", "content": "Punto di ritorno confermato: Vieste. Per aggiornare i link, indica il mezzo di trasporto."},
            {"type": "human", "content": "in bicicletta"},
        ], stops, 1))
        card = events[-1]["content"]
        back = parse_qs(urlparse(card.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Vieste"], back["origin"])
        self.assertEqual(["bicycling"], back["travelmode"])
        self.assertNotIn("return_point", [event["type"] for event in events])
        agent.agent_executor.stream.assert_not_called()

    def test_inconsistent_route_card_modes_do_not_guess_a_transport(self):
        agent = self.make_agent()
        card = (
            "### Percorso calcolato\nFonte: Google Maps  \nMezzo: auto\n"
            "### Percorso calcolato\nFonte: Google Maps  \nMezzo: a piedi\n"
            "Dove inizia il ritorno?\n1. Vieste\n2. Peschici"
        )
        events = list(agent.stream([
            {"type": "ai", "content": card}, {"type": "human", "content": "1"},
        ], ["Roma", "Vieste", "Peschici", "Roma"]))
        self.assertIn({"type": "return_point", "indice_ritorno": 1}, events)
        self.assertIn("mezzo", events[-1]["content"].lower())
        self.assertNotIn("google.com/maps", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_initial_stop_update_infers_simple_round_trip_return(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": ["Roma", "Vieste", "Roma"], "mezzo": "auto"}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Roma Vieste Roma, in auto"}]))
        self.assertIn({"type": "stops_update", "tappe": ["Roma", "Vieste", "Roma"], "indice_ritorno": 1}, events)
        self.assertIn("[Ritorno]", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_saved_simple_round_trip_without_index_can_be_used_for_return_additions(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "aggiungi_tappa",
                "args": {"luogo": "Peschici", "tratto": "ritorno", "mezzo": "auto"},
                "id": "add-1", "type": "tool_call",
            }]),
            AIMessage(content="Aggiunta."),
        ])
        agent = self.make_agent()
        agent.agent_executor = create_react_agent(model, agent.tools)
        with patch("travel_agent_api.tools.stop_order.GoogleSearch") as place_search:
            place_search.return_value.get_dict.return_value = {}
            events = list(agent.stream(
                [{"type": "human", "content": "Aggiungi Peschici al ritorno"}],
                ["Roma", "Vieste", "Roma"], None,
            ))
        self.assertIn({
            "type": "stops_update", "tappe": ["Roma", "Vieste", "Peschici", "Roma"], "indice_ritorno": 1,
        }, events)
        self.assertIn("[Ritorno]", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_alternative_routes_or_explicit_no_save_do_not_create_saved_stops(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        routes = [calcola_percorso.invoke({
            "tappe": [{"luogo": "Roma"}, {"luogo": destination}], "mezzo": "auto",
        }) for destination in ("Vieste", "Bari")]
        agent = self.make_agent()
        for request, results in [
            ("Mostra due alternative", routes),
            ("Calcola il percorso senza salvare le tappe", routes[:1]),
            ("Calcola il percorso senza modificare le tappe", routes[:1]),
        ]:
            with self.subTest(request=request):
                agent.agent_executor.stream.return_value = iter([
                    (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id=str(index)),
                     {"langgraph_node": "tools"}) for index, route in enumerate(results)
                ])
                events = list(agent.stream([{"type": "human", "content": request}]))
                self.assertNotIn("stops_update", [event["type"] for event in events])

    def test_addition_cannot_replace_saved_departure_or_existing_stops(self):
        agent = self.make_agent()
        for modified in (["Roma Termini", "Vieste", "Roma"], ["Roma", "Roma Termini", "Roma"]):
            with self.subTest(modified=modified):
                agent.agent_executor.stream.return_value = iter([
                    (ToolMessage(content=json.dumps({"tappe": modified, "mezzo": "auto", "indice_ritorno": 1}),
                                 name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
                ])
                events = list(agent.stream(
                    [{"type": "human", "content": "Aggiungi Roma Termini senza modificare il resto"}],
                    ["Roma", "Vieste", "Roma"], 1,
                ))
                self.assertNotIn("stops_update", [event["type"] for event in events])
                self.assertIn("invariate", events[-1]["content"])

    def test_addition_with_saved_stops_can_add_without_replacing_them(self):
        agent = self.make_agent()
        stops = ["Roma", "Roma Termini", "Vieste", "Roma"]
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": stops, "indice_ritorno": 2}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream(
            [{"type": "human", "content": "Aggiungi Roma Termini senza modificare il resto"}],
            ["Roma", "Vieste", "Roma"], 1,
        ))
        self.assertIn({"type": "stops_update", "tappe": stops, "indice_ritorno": 2}, events)

    @patch("travel_agent_api.tools.stop_order.GoogleSearch")
    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_followup_addition_uses_saved_route_and_keeps_departure(self, route_search, place_search):
        route_search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        coordinates = {"Roma": (41.9, 12.5), "Vieste": (41.9, 16.2), "Roma Termini": (41.901, 12.501)}
        def place_result(params):
            lat, lon = coordinates[params["q"]]
            return type("Search", (), {
                "get_dict": lambda self: {"local_results": [{"gps_coordinates": {"latitude": lat, "longitude": lon}}]},
            })()
        place_search.side_effect = place_result
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in ["Roma", "Vieste", "Roma"]],
            "mezzo": "auto", "indice_ritorno": 1,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        first = list(agent.stream([{"type": "human", "content": "Scegli tu per me"}]))
        saved = next(event for event in first if event["type"] == "stops_update")
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "aggiungi_tappa",
                "args": {"luogo": "Roma Termini", "tratto": "andata", "mezzo": "auto"},
                "id": "add-1", "type": "tool_call",
            }]),
            AIMessage(content="Aggiunta."),
        ])
        agent.agent_executor = create_react_agent(model, agent.tools)
        events = list(agent.stream(
            [{"type": "human", "content": "Aggiungi Roma Termini all'andata"}],
            saved["tappe"], saved["indice_ritorno"],
        ))
        self.assertIn({
            "type": "stops_update", "tappe": ["Roma", "Roma Termini", "Vieste", "Roma"],
            "indice_ritorno": 2,
        }, events)
        self.assertIn("Roma Termini", events[-1]["content"])

    def test_professional_in_progress_review_disables_proposal_tool(self):
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            agent = Agent("identity", "professionale", review_in_progress=True)
        self.assertNotIn("prepara_proposta_itinerario", {tool.name for tool in agent.tools})
        self.assertIn("modifiche incomplete", agent._build_history([])[0]["content"])

    def test_professional_proposal_omits_generated_descriptions(self):
        result = prepara_proposta_itinerario.invoke({
            "titolo": "Roma", "type": "trip",
            "data_inizio": "2027-04-15", "data_fine": "2027-04-17",
            "giorni": [{
                "numero": 1, "citta": "Rome", "intro": "Testo inventato",
                "servizi": [
                    {"tipo": "Meal", "titolo": "Lunch", "descrizione": "Vista inventata"},
                    {"tipo": "Visit", "titolo": "Museum", "inclusioni": ["Ticket"]},
                ],
            }, {"numero": 2, "servizi": []}],
        })
        days = json.loads(result)["giorni"]
        self.assertNotIn("intro", days[0])
        self.assertNotIn("descrizione", days[0]["servizi"][0])
        self.assertEqual("Lunch", days[0]["servizi"][0]["titolo"])
        self.assertEqual(["Ticket"], days[0]["servizi"][1]["inclusioni"])
        self.assertEqual([], days[1]["servizi"])

    def test_professional_missing_update_does_not_claim_changes_were_applied(self):
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            agent = Agent("identity", "professionale")
        proposal = {
            "titolo": "Roma", "type": "trip", "data_inizio": "2027-04-15",
            "data_fine": "2027-04-17", "giorni": [{
                "numero": 1, "servizi": [{"tipo": "Accommodation", "titolo": "Hotel"}],
            }],
        }
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Pernottamento rimosso."), {"langgraph_node": "agent"}),
        ])
        answer = list(agent.stream(
            [{"type": "human", "content": "Rimuovi il pernottamento"}], professional_proposal=proposal,
        ))[-1]["content"]
        self.assertIn("non è stata aggiornata", answer)
        self.assertNotIn("Pernottamento rimosso", answer)
        history = agent.agent_executor.stream.call_args.args[0]["messages"]
        self.assertIn('"titolo": "Hotel"', history[0]["content"])

    @patch("httpx.post")
    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_professional_prepares_proposal_without_saving_even_when_asked(self, search, post):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "calcola_percorso",
                "args": {"tappe": [{"luogo": "Roma"}, {"luogo": "Firenze"}], "mezzo": "auto"},
                "id": "route-1", "type": "tool_call",
            }]),
            AIMessage(content="", tool_calls=[{
                "name": "prepara_proposta_itinerario",
                "args": {"titolo": "Group trip", "type": "trip", "persone": 20,
                         "data_inizio": "2027-01-01", "data_fine": "2027-01-03",
                         "giorni": [{"numero": 1, "citta": "Rome", "intro": "Testo inventato",
                                     "servizi": [{"tipo": "Meal", "titolo": "Lunch",
                                                  "descrizione": "Vista inventata"}]}]},
                "id": "save-1", "type": "tool_call",
            }]),
            AIMessage(content="Bozza salvata per 20 persone."),
        ])
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            agent = Agent("identity", "professionale")
        agent.agent_executor = create_react_agent(model, agent.tools)
        events = list(agent.stream([{"type": "human", "content": "Confermo: salva la bozza e calcola il percorso"}]))
        self.assertNotIn("Bozza salvata", events[-1]["content"])
        self.assertIn("revisione", events[-1]["content"])
        self.assertIn("[Vedi tragitto]", events[-1]["content"])
        proposal = next(event["proposal"] for event in events if event["type"] == "professional_proposal")
        self.assertEqual(20, proposal["persone"])
        self.assertNotIn("intro", proposal["giorni"][0])
        self.assertNotIn("descrizione", proposal["giorni"][0]["servizi"][0])
        post.assert_not_called()
        self.assertNotIn("stops_update", [event["type"] for event in events])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_professional_route_only_does_not_duplicate_model_route_details(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        routes = [calcola_percorso.invoke({
            "tappe": [{"luogo": "Roma"}, {"luogo": "Firenze"}], "mezzo": mezzo,
        }) for mezzo in ("auto", "mezzi_pubblici")]
        for request in (
            "Calcola il percorso, senza modificare il programma.",
            "in auto o mezzi",
        ):
            with self.subTest(request=request), \
                 patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
                 patch("travel_agent_api.services.agent_service.create_react_agent"):
                agent = Agent("identity", "professionale")
                agent.agent_executor.stream.return_value = iter([
                    (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id=str(i)),
                     {"langgraph_node": "tools"})
                    for i, route in enumerate(routes)
                ] + [(AIMessage(content="Distanza inventata e [link](https://www.google.com/maps/dir/?inventato=1)"),
                      {"langgraph_node": "agent"})])
                answer = list(agent.stream([{"type": "human", "content": request}]))[-1]["content"]
                self.assertEqual(2, answer.count("### Percorso calcolato"))
                self.assertNotIn("Distanza inventata", answer)
                self.assertNotIn("percorso nella scheda seguente", answer)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_graph_uses_calculated_stops_and_links_instead_of_model_answer(self, search):
        search.return_value.get_dict.return_value = {
            "directions": [{"formatted_distance": "1 km", "formatted_duration": "15 min", "trips": []}]
        }
        tappe = [{"luogo": "Partenza"}, {"luogo": "Ristorante Da Clara"}, {"luogo": "Arrivo"}]
        model = FakeModel(responses=[
            AIMessage(content="Preparazione.", tool_calls=[{
                "name": "calcola_percorso", "args": {"tappe": tappe, "mezzo": "auto"},
                "id": "route-1", "type": "tool_call",
            }]),
            AIMessage(content="Pranzo da Clara. [Mappa](https://www.google.com/maps/dir/?waypoints=Da+Maria)"),
        ])
        agent = self.make_agent()
        agent.agent_executor = create_react_agent(model, [calcola_percorso])
        events = list(agent.stream([{"role": "user", "content": "Prepara il percorso"}]))
        card = events[-1]["content"]
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("Ristorante Da Clara", card)
        self.assertNotIn("Da Maria", card)
        self.assertIn("1 km", card)
        url = card.split("[Vedi tragitto](", 1)[1].split(")", 1)[0]
        params = parse_qs(urlparse(url).query)
        self.assertEqual(["Ristorante Da Clara"], params["waypoints"])
        self.assertEqual(["Partenza"], params["origin"])
        self.assertEqual(["Arrivo"], params["destination"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_route_card_shows_summary_without_turn_by_turn_directions(self, search):
        search.return_value.get_dict.return_value = {
            "directions": [{
                "formatted_distance": "8 km",
                "formatted_duration": "12 min",
                "trips": [{
                    "title": "Prendi la strada provinciale",
                    "details": [{"title": "Svolta a sinistra"}],
                }],
            }]
        }
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": "L'Aquila"}, {"luogo": "Calascio"}],
            "mezzo": "auto",
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])

        card = list(agent.stream([]))[-1]["content"]
        self.assertIn("L'Aquila", card)
        self.assertNotIn("&#x27;", card)
        self.assertIn("8 km", card)
        self.assertIn("12 min", card)
        self.assertIn("[Vedi tragitto]", card)
        self.assertNotIn("Prendi la strada provinciale", card)
        self.assertNotIn("Svolta a sinistra", card)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_six_stop_card_shows_outbound_and_return_from_rocca(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = ["Cisterna", "Santo Stefano", "Rocca", "Pane Amaro", "Ariccia", "Cisterna"]
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops],
            "mezzo": "auto",
            "indice_ritorno": 2,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        card = list(agent.stream([], stops, 2))[-1]["content"]
        outward = parse_qs(urlparse(card.split("[Andata](", 1)[1].split(")", 1)[0]).query)
        back = parse_qs(urlparse(card.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Cisterna"], outward["origin"])
        self.assertEqual(["Rocca"], outward["destination"])
        self.assertEqual(["Santo Stefano"], outward["waypoints"])
        self.assertEqual(["Rocca"], back["origin"])
        self.assertEqual(["Cisterna"], back["destination"])
        self.assertEqual(["Pane Amaro|Ariccia"], back["waypoints"])

    def test_pet_friendly_label_is_removed_when_no_result_confirms_animals(self):
        agent = self.make_agent()
        for status, expected in (("non verificato", False), ("menzionati nei dati", True)):
            agent.agent_executor.stream.return_value = iter([
                (ToolMessage(content='{"risultati": [{"animali": "%s"}]}' % status, name="cerca_luoghi",
                             tool_call_id="1"), {}),
                (AIMessage(content="Alloggi Pet-Friendly"), {"langgraph_node": "agent"}),
            ])
            events = list(agent.stream([]))
            self.assertEqual(expected, events[-1]["type"] == "chunk")
            if not expected:
                self.assertNotIn("Pet-Friendly", events[-1]["content"])

    def test_unverified_route_link_is_replaced_and_regular_text_is_preserved(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Percorso https://www.google.com/maps/"), {"langgraph_node": "agent"}),
            (AIMessage(content="dir/?origin=A&destination=B"), {"langgraph_node": "agent"}),
        ])
        events = list(agent.stream([]))
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("senza averlo calcolato", events[-1]["content"])
        self.assertNotIn("maps/dir", events[-1]["content"])

        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Risposta normale"), {"langgraph_node": "agent"}),
        ])
        self.assertEqual([{"type": "chunk", "content": "Risposta normale"}], list(agent.stream([])))

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_request_to_resend_route_retries_without_trusting_model_link(self, search):
        stops = ["Cisterna", "Santo Stefano", "Rocca", "Pane Amaro", "Ariccia", "Cisterna"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Percorso: https://www.google.com/maps/dir/?inventato=1"),
             {"langgraph_node": "agent"}),
        ])
        agent.model.bind_tools.return_value.invoke.return_value = AIMessage(content="", tool_calls=[{
            "name": "calcola_percorso",
            "args": {"tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 2},
            "id": "retry", "type": "tool_call",
        }])
        events = list(agent.stream([{"type": "human", "content": "Puoi rimandarmi programma e percorso?"}], stops, 2))
        card = events[-1]["content"]
        self.assertIn("[Andata]", card)
        self.assertIn("[Ritorno]", card)
        self.assertNotIn("inventato=1", card)
        self.assertEqual(5, search.call_count)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_resend_rejects_retry_that_changes_saved_stops(self, search):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Non riesco a generare un link."), {"langgraph_node": "agent"}),
        ])
        agent.model.bind_tools.return_value.invoke.return_value = AIMessage(content="", tool_calls=[{
            "name": "calcola_percorso",
            "args": {"tappe": [{"luogo": "Roma"}, {"luogo": "Firenze"}], "mezzo": "auto"},
            "id": "retry", "type": "tool_call",
        }])
        events = list(agent.stream([{"type": "human", "content": "E il link maps?"}], ["Roma", "Milano"]))
        self.assertIn("Non sono riuscito", events[-1]["content"])
        search.assert_not_called()

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_resend_does_not_show_route_with_different_stops(self, search):
        stops = ["Roma", "Milano"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        wrong_route = {
            "fonte": "Google Maps tramite SerpApi", "mezzo": "auto",
            "tratti": [{"da": "Roma", "a": "Firenze", "stato": "nessun percorso trovato"}],
            "link_maps": [{"da": "Roma", "a": "Firenze", "url": "https://example.com"}],
            "nota": "Tempi indicativi",
        }
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(wrong_route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        agent.model.bind_tools.return_value.invoke.return_value = AIMessage(content="", tool_calls=[{
            "name": "calcola_percorso", "args": {"tappe": [{"luogo": s} for s in stops], "mezzo": "auto"},
            "id": "retry", "type": "tool_call",
        }])
        events = list(agent.stream([{"type": "human", "content": "Rimandami il percorso"}], stops))
        self.assertTrue(all("Firenze" not in event.get("content", "") for event in events))
        self.assertIn("Milano", events[-1]["content"])

    def test_unverified_route_link_does_not_discard_restaurant_options(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content='{"risultati":[{"title":"McDonald’s Roma","address":"Via Esempio 1"}]}',
                         name="cerca_luoghi", tool_call_id="1"), {"langgraph_node": "tools"}),
            (AIMessage(content="Puoi valutare McDonald’s Roma, Via Esempio 1. "),
             {"langgraph_node": "agent"}),
            (AIMessage(content="[Percorso](https://www.google.com/maps/"), {"langgraph_node": "agent"}),
            (AIMessage(content="dir/?api=1&origin=Roma&destination=Milano). Vuoi aggiungerlo?"),
             {"langgraph_node": "agent"}),
        ])

        events = list(agent.stream([{"role": "user", "content": "Aggiungiamo un McDonald a cena?"}], ["Roma"]))
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("McDonald’s Roma, Via Esempio 1", events[-1]["content"])
        self.assertIn("Vuoi aggiungerlo?", events[-1]["content"])
        self.assertNotIn("google.com/maps/dir", events[-1]["content"])
        self.assertIn("non verificato", events[-1]["content"])

    def test_removal_of_unverified_routes_preserves_place_links(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content=(
                "[Locale](https://www.google.com/maps/search/?api=1&query=Roma) "
                "Percorsi: https://maps.google.com/maps/dir/A/B e https://maps.app.goo.gl/example"
            )), {"langgraph_node": "agent"}),
        ])
        result = list(agent.stream([]))[-1]["content"]
        self.assertIn("[Locale](https://www.google.com/maps/search/?api=1&query=Roma)", result)
        self.assertEqual(2, result.count("(percorso non verificato)"))
        self.assertNotIn("maps.app.goo.gl", result)
        self.assertNotIn("maps.google.com/maps/dir", result)

    @patch("travel_agent_api.tools.places_finder.GoogleSearch")
    def test_restaurant_search_can_update_stops_and_calculate_route(self, search):
        search.return_value.get_dict.return_value = {
            "local_results": [{"title": "Fast food Roma", "address": "Via Esempio 1, Roma"}]
        }
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "cerca_luoghi", "args": {"query": "fast food Roma"},
                "id": "search-1", "type": "tool_call",
            }]),
            AIMessage(content="", tool_calls=[{
                "name": "aggiorna_tappe", "args": {"tappe": ["Roma", "Fast food Roma, Via Esempio 1"], "mezzo": "auto"},
                "id": "proposal-1", "type": "tool_call",
            }]),
            AIMessage(content="Proposta da confermare."),
        ])
        agent = self.make_agent()
        agent.agent_executor = create_react_agent(model, [cerca_luoghi, aggiorna_tappe])
        with patch("travel_agent_api.tools.routes_finder.GoogleSearch") as directions:
            directions.return_value.get_dict.return_value = {
                "directions": [{"formatted_distance": "1 km", "formatted_duration": "15 min", "trips": []}]
            }
            events = list(agent.stream([{"role": "user", "content": "Aggiungi una sosta per cena"}], ["Roma"]))
        self.assertIn({"type": "stops_update", "tappe": ["Roma", "Fast food Roma, Via Esempio 1"], "indice_ritorno": None}, events)
        self.assertIn("Tappe aggiornate.", events[-1]["content"])
        self.assertIn("[Vedi tragitto]", events[-1]["content"])
        self.assertIn("Fast food Roma, Via Esempio 1", events[-1]["content"])
        search.assert_called_once()

    def test_stop_update_without_transport_asks_for_transport(self):
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "aggiorna_tappe", "args": {"tappe": ["Roma", "Ristorante B"]},
                "id": "proposal-1", "type": "tool_call",
            }]),
            AIMessage(content="Tappe aggiornate."),
        ])
        agent = self.make_agent()
        agent.agent_executor = create_react_agent(model, [aggiorna_tappe])
        confirmed = ["Roma", "Ristorante A"]
        events = list(agent.stream([{"role": "user", "content": "Cambia ristorante"}], confirmed))
        self.assertIn({"type": "stops_update", "tappe": ["Roma", "Ristorante B"], "indice_ritorno": None}, events)
        self.assertIn("indica il mezzo", events[-1]["content"])
        self.assertEqual(["Roma", "Ristorante A"], confirmed)
        history = agent._build_history([], confirmed)
        self.assertIn('"Ristorante A"', history[0]["content"])

    def test_claimed_update_without_tool_result_is_not_presented_as_real(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Ho aggiornato la proposta delle tappe includendo una sosta. "), {"langgraph_node": "agent"}),
            (AIMessage(content='Controlla la nuova lista e scegli "Conferma tappe" o "Annulla proposta".'), {"langgraph_node": "agent"}),
        ])

        events = list(agent.stream([{"role": "user", "content": "Aggiungi una sosta"}], ["Roma"]))
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("Non è stato possibile aggiornare", events[-1]["content"])
        self.assertNotIn("stops_update", [event["type"] for event in events])

    def test_suggesting_a_place_without_claiming_an_update_remains_normal_text(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Puoi valutare un ristorante a Roma. Vuoi aggiungerlo?"), {"langgraph_node": "agent"}),
        ])
        self.assertEqual(
            [{"type": "chunk", "content": "Puoi valutare un ristorante a Roma. Vuoi aggiungerlo?"}],
            list(agent.stream([], ["Roma"])),
        )

    def test_update_replaces_misleading_model_text(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Ho già aggiornato le tue tappe."), {"langgraph_node": "agent"}),
            (ToolMessage(content='{"tappe":["Roma","Milano"]}', name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
            (AIMessage(content="Modifica confermata."), {"langgraph_node": "agent"}),
        ])
        events = list(agent.stream([], ["Roma"]))
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("Tappe aggiornate", events[-1]["content"])
        self.assertNotIn("già aggiornato", events[-1]["content"])
        self.assertNotIn("Modifica confermata", events[-1]["content"])

    def test_same_stops_do_not_claim_a_change(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content='{"tappe":["Roma"]}', name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([], ["Roma"]))
        self.assertIn("Le tappe sono già aggiornate.", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_failed_route_keeps_stop_update_and_reports_failure(self, search):
        search.return_value.get_dict.return_value = {"error": "segreto"}
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content='{"tappe":["Roma","Milano"],"mezzo":"auto"}',
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([], ["Roma"]))
        self.assertIn({"type": "stops_update", "tappe": ["Roma", "Milano"], "indice_ritorno": None}, events)
        self.assertIn("Non è stato possibile aggiornare il percorso", events[-1]["content"])
        self.assertNotIn("segreto", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_stop_update_routes_back_from_the_requested_stop(self, search):
        stops = ["Cisterna", "Santo Stefano", "Rocca", "Pane Amaro", "Ariccia", "Cisterna"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": stops, "mezzo": "auto", "indice_ritorno": 2}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([], stops[:-2] + [stops[-1]], 2))
        card = events[-1]["content"]
        outward = parse_qs(urlparse(card.split("[Andata](", 1)[1].split(")", 1)[0]).query)
        back = parse_qs(urlparse(card.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Rocca"], outward["destination"])
        self.assertEqual(["Rocca"], back["origin"])
        self.assertEqual(["Pane Amaro|Ariccia"], back["waypoints"])
        self.assertEqual(["Cisterna"], back["destination"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_long_updated_route_preserves_all_stops(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = [f"Tappa {i}" for i in range(13)]
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": stops, "mezzo": "auto"}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([], []))
        self.assertEqual(12, search.call_count)
        self.assertIn("Tappa 12", events[-1]["content"])
        self.assertEqual(2, events[-1]["content"].count("### Percorso calcolato"))

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_resend_includes_program_and_preserves_return_point_when_tool_omits_it(self, search):
        stops = ["Cisterna", "Santo Stefano", "Montanara", "Rocca", "Ariccia", "Cisterna"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto",
        })
        agent = self.make_agent()
        agent.model.invoke.return_value = AIMessage(content="### Programma\nPranzo alla Montanara.")
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream(
            [{"type": "human", "content": "Rimandami programma e percorso"}], stops, 3,
        ))
        answer = events[-1]["content"]
        self.assertIn("### Programma\nPranzo alla Montanara.", answer)
        self.assertIn("### Percorso calcolato", answer)
        outward = parse_qs(urlparse(answer.split("[Andata](", 1)[1].split(")", 1)[0]).query)
        back = parse_qs(urlparse(answer.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Rocca"], outward["destination"])
        self.assertEqual(["Rocca"], back["origin"])
        self.assertEqual(["Ariccia"], back["waypoints"])
        self.assertEqual(5, search.call_count)
        instructions = agent.model.invoke.call_args.args[0][-1]["content"]
        self.assertIn('"Montanara"', instructions)
        self.assertIn('"Ariccia"', instructions)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_initial_trip_request_includes_program_after_updating_stops(self, search):
        stops = ["Casa", "Pranzo", "Rocca", "Casa"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.model.invoke.return_value = AIMessage(content="### Programma\nPranzo e visita a Rocca.")
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": stops, "mezzo": "auto", "indice_ritorno": 2}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Organizza una gita in auto"}]))
        self.assertIn({"type": "stops_update", "tappe": stops, "indice_ritorno": None}, events)
        self.assertIn("### Programma", events[-1]["content"])
        self.assertIn("Dove inizia il ritorno?", events[-1]["content"])
        self.assertNotIn("[Ritorno]", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_resend_via_unchanged_stop_update_keeps_program_and_return(self, search):
        stops = ["Casa", "Pranzo", "Rocca", "Cena", "Casa"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.model.invoke.return_value = AIMessage(content="### Programma\nPranzo e cena.")
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": stops, "mezzo": "auto"}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream(
            [{"type": "human", "content": "Puoi rimandarmi il programma e il percorso aggiornati?"}],
            stops, 2,
        ))
        self.assertIn({"type": "stops_update", "tappe": stops, "indice_ritorno": 2}, events)
        answer = events[-1]["content"]
        self.assertIn("### Programma", answer)
        self.assertIn("[Andata]", answer)
        self.assertIn("[Ritorno]", answer)
        self.assertNotIn("Le tappe sono già aggiornate", answer)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_retry_uses_saved_return_point_when_model_omits_it(self, search):
        stops = ["Casa", "Rocca", "Cena", "Casa"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Non riesco a trovare il link."), {"langgraph_node": "agent"}),
        ])
        agent.model.bind_tools.return_value.invoke.return_value = AIMessage(content="", tool_calls=[{
            "name": "calcola_percorso",
            "args": {"tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto"},
            "id": "retry", "type": "tool_call",
        }])
        answer = list(agent.stream([{"type": "human", "content": "Rimandami il percorso"}], stops, 1))[-1]["content"]
        back = parse_qs(urlparse(answer.split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Rocca"], back["origin"])
        self.assertEqual(["Cena"], back["waypoints"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_resend_does_not_replace_saved_return_point_with_model_guess(self, search):
        stops = ["Casa", "Rocca", "Cena", "Casa"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 2,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Rimandami il percorso"}], stops, 1))
        back = parse_qs(urlparse(events[-1]["content"].split("[Ritorno](", 1)[1].split(")", 1)[0]).query)
        self.assertEqual(["Rocca"], back["origin"])
        self.assertNotIn("return_point", [event["type"] for event in events])

    def test_resend_does_not_change_saved_stops(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content='{"tappe":["Casa","Altro"]}', name="aggiorna_tappe", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream(
            [{"type": "human", "content": "Rimandami il percorso"}], ["Casa", "Rocca", "Casa"], 1,
        ))
        self.assertNotIn("stops_update", [event["type"] for event in events])
        self.assertIn("senza modificare le tappe", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_saved_return_point_tracks_insertions_and_is_cleared_if_removed(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        old = ["Casa", "Rocca", "Casa"]
        for updated, expected in [
            (["Casa", "Pranzo", "Rocca", "Casa"], 2),
            (["Casa", "Pranzo", "Casa"], None),
        ]:
            agent.agent_executor.stream.return_value = iter([
                (ToolMessage(content=json.dumps({"tappe": updated, "mezzo": "auto"}),
                             name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
            ])
            events = list(agent.stream([], old, 1))
            self.assertIn({"type": "stops_update", "tappe": updated, "indice_ritorno": expected}, events)
            if expected is not None:
                self.assertIn("[Andata]", events[-1]["content"])
                self.assertIn("[Ritorno]", events[-1]["content"])

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_new_return_point_is_saved_when_existing_stops_are_calculated(self, search):
        stops = ["Casa", "Rocca", "Casa"]
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": stop} for stop in stops], "mezzo": "auto", "indice_ritorno": 1,
        })
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([{"type": "human", "content": "Dividi il percorso a Rocca"}], stops))
        self.assertIn({"type": "return_point", "indice_ritorno": 1}, events)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_long_route_labels_return_at_group_boundary(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        stops = [f"Tappa {i}" for i in range(13)]
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps({"tappe": stops, "mezzo": "auto", "indice_ritorno": 11}),
                         name="aggiorna_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        answer = list(agent.stream([], []))[-1]["content"]
        self.assertIn("[Andata - tratto 1]", answer)
        self.assertIn("[Ritorno]", answer)

    @patch("travel_agent_api.tools.routes_finder.GoogleSearch")
    def test_program_generation_error_keeps_route_and_reports_failure(self, search):
        search.return_value.get_dict.return_value = {"directions": [{"trips": []}]}
        agent = self.make_agent()
        agent.model.invoke.return_value = AIMessage(content="https://www.google.com/maps/dir/?inventato=1")
        route = calcola_percorso.invoke({
            "tappe": [{"luogo": "A"}, {"luogo": "B"}], "mezzo": "auto",
        })
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"),
             {"langgraph_node": "tools"}),
        ])
        answer = list(agent.stream([{"type": "human", "content": "Mostra programma e percorso"}]))[-1]["content"]
        self.assertIn("Non è stato possibile preparare il programma", answer)
        self.assertIn("[Vedi tragitto]", answer)
        self.assertNotIn("inventato=1", answer)

    def test_multiple_tool_results_keep_every_card_and_run_uses_the_same_output(self):
        agent = self.make_agent()
        route = {
            "fonte": "Google Maps tramite SerpApi",
            "mezzo": "auto",
            "tratti": [{"da": "A", "a": "B", "stato": "nessun percorso trovato"}],
            "link_maps": [{"da": "A", "a": "B", "url": "https://www.google.com/maps/dir/?api=1"}],
            "nota": "Tempi indicativi",
        }
        def messages():
            return iter([
                (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="1"), {"langgraph_node": "tools"}),
                (ToolMessage(content=json.dumps(route), name="calcola_percorso", tool_call_id="2"), {"langgraph_node": "tools"}),
                (AIMessage(content="Testo inventato"), {"langgraph_node": "agent"}),
            ])

        agent.agent_executor.stream.side_effect = lambda *args, **kwargs: messages()
        events = list(agent.stream([]))
        self.assertEqual(["replace", "replace", "replace"], [event["type"] for event in events])
        self.assertEqual(2, events[-1]["content"].count("### Percorso calcolato"))
        self.assertIn("quale percorso", events[-1]["content"])
        self.assertNotIn("Testo inventato", events[-1]["content"])
        self.assertEqual(events[-1]["content"], agent.run([]))


if __name__ == "__main__":
    unittest.main()
