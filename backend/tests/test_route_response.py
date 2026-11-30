import json
import unittest
from unittest.mock import patch
from urllib.parse import parse_qs, urlparse

from langchain_core.language_models.fake_chat_models import FakeMessagesListChatModel
from langchain_core.messages import AIMessage, ToolMessage
from langgraph.prebuilt import create_react_agent

from travel_agent_api.services.agent_service import Agent
from travel_agent_api.tools.routes_finder import calcola_percorso
from travel_agent_api.tools.stop_proposal import proponi_tappe


class FakeModel(FakeMessagesListChatModel):
    def bind_tools(self, tools, **kwargs):
        return self


class RouteResponseTest(unittest.TestCase):
    def make_agent(self):
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            return Agent("identity")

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

    def test_stop_proposal_is_sent_for_confirmation_without_modifying_confirmed_stops(self):
        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "proponi_tappe", "args": {"tappe": ["Roma", "Ristorante B"]},
                "id": "proposal-1", "type": "tool_call",
            }]),
            AIMessage(content="La modifica attende conferma."),
        ])
        agent = self.make_agent()
        agent.agent_executor = create_react_agent(model, [proponi_tappe])
        confirmed = ["Roma", "Ristorante A"]
        events = list(agent.stream([{"role": "user", "content": "Cambia ristorante"}], confirmed))
        self.assertIn({"type": "stop_proposal", "tappe": ["Roma", "Ristorante B"]}, events)
        self.assertEqual(["Roma", "Ristorante A"], confirmed)
        history = agent._build_history([], confirmed)
        self.assertIn('"Ristorante A"', history[0]["content"])

    def test_claimed_proposal_without_tool_result_is_not_presented_as_real(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Ho aggiornato la proposta delle tappe includendo una sosta. "), {"langgraph_node": "agent"}),
            (AIMessage(content='Controlla la nuova lista e scegli "Conferma tappe" o "Annulla proposta".'), {"langgraph_node": "agent"}),
        ])

        events = list(agent.stream([{"role": "user", "content": "Aggiungi una sosta"}], ["Roma"]))
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("non è stata creata", events[-1]["content"])
        self.assertNotIn("stop_proposal", [event["type"] for event in events])

    def test_suggesting_a_place_without_claiming_an_update_remains_normal_text(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Puoi valutare un ristorante a Roma. Vuoi aggiungerlo?"), {"langgraph_node": "agent"}),
        ])
        self.assertEqual(
            [{"type": "chunk", "content": "Puoi valutare un ristorante a Roma. Vuoi aggiungerlo?"}],
            list(agent.stream([], ["Roma"])),
        )

    def test_proposal_replaces_misleading_model_text_and_waits_for_confirmation(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (AIMessage(content="Ho già aggiornato le tue tappe."), {"langgraph_node": "agent"}),
            (ToolMessage(content='{"tappe":["Roma","Milano"]}', name="proponi_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
            (AIMessage(content="Modifica confermata."), {"langgraph_node": "agent"}),
        ])
        events = list(agent.stream([], ["Roma"]))
        self.assertEqual("replace", events[-1]["type"])
        self.assertIn("senza la tua approvazione", events[-1]["content"])
        self.assertNotIn("già aggiornato", events[-1]["content"])
        self.assertNotIn("Modifica confermata", events[-1]["content"])

    def test_proposal_equal_to_confirmed_stops_does_not_request_confirmation(self):
        agent = self.make_agent()
        agent.agent_executor.stream.return_value = iter([
            (ToolMessage(content='{"tappe":["Roma"]}', name="proponi_tappe", tool_call_id="1"), {"langgraph_node": "tools"}),
        ])
        events = list(agent.stream([], ["Roma"]))
        self.assertEqual("Nessuna modifica alle tappe confermate.", events[-1]["content"])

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
        self.assertEqual(["replace", "replace"], [event["type"] for event in events])
        self.assertEqual(2, events[-1]["content"].count("### Percorso calcolato"))
        self.assertNotIn("Testo inventato", events[-1]["content"])
        self.assertEqual(events[-1]["content"], agent.run([]))


if __name__ == "__main__":
    unittest.main()
