import hashlib
import hmac
import json
import os
import time
import unittest
from unittest.mock import patch
from uuid import uuid4

from fastapi.testclient import TestClient
import httpx
from langchain_core.messages import AIMessage
from langchain_core.language_models.fake_chat_models import FakeMessagesListChatModel
from langchain_core.outputs import ChatGeneration, LLMResult
from langchain_core.tools import tool
from langchain_openai import ChatOpenAI

from travel_agent_api.main import app
from travel_agent_api.services.usage import Usage, persist_usage, serp_result, usage_scope
from travel_agent_api.tools.places_finder import cerca_luoghi


class FakeModel(FakeMessagesListChatModel):
    def bind_tools(self, tools, **kwargs):
        return self


class UsageTests(unittest.TestCase):
    def test_tokens_and_missing_usage_are_counted_without_content(self):
        usage = Usage()
        first, second = uuid4(), uuid4()
        usage.on_chat_model_start({}, [["private"]], run_id=first)
        usage.on_llm_end(LLMResult(generations=[[ChatGeneration(message=AIMessage(
            content="private", usage_metadata={
                "input_tokens": 20, "output_tokens": 7, "total_tokens": 27,
                "input_token_details": {"cache_read": 5},
            },
        ))]]), run_id=first)
        usage.on_chat_model_start({}, [[]], run_id=second)
        usage.on_llm_error(RuntimeError("private"), run_id=second)
        data = usage.payload("failed")
        self.assertEqual((2, 1, 1), (data["openai_calls"], data["openai_failed"], data["openai_missing_usage"]))
        self.assertEqual((20, 7, 5), (data["input_tokens"], data["output_tokens"], data["cached_input_tokens"]))
        self.assertNotIn("private", json.dumps(data))

    def test_serp_success_and_error_are_recorded(self):
        usage = Usage()
        with patch("travel_agent_api.tools.places_finder.GoogleSearch") as search, usage_scope(usage):
            search.return_value.get_dict.return_value = {"local_results": []}
            cerca_luoghi.invoke({"query": "private"})
            search.return_value.get_dict.return_value = {"error": "private"}
            with self.assertRaises(RuntimeError):
                cerca_luoghi.invoke({"query": "private"})
            search.return_value.get_dict.side_effect = TimeoutError("private")
            with self.assertRaises(TimeoutError):
                serp_result(search.return_value)
        self.assertEqual((3, 2), (usage.serpapi_calls, usage.serpapi_failed))
        self.assertNotIn("private", json.dumps(usage.payload("completed")))

    def test_interrupted_model_run_marks_token_usage_as_missing(self):
        usage = Usage()
        usage.on_chat_model_start({}, [[]], run_id=uuid4())
        data = usage.payload("interrupted")
        self.assertEqual((1, 1, 0), (data["openai_calls"], data["openai_missing_usage"], data["input_tokens"]))

    def test_persistence_failure_is_logged_without_leaking_details(self):
        with patch.dict(os.environ, {"INTERNAL_API_TOKEN": "test-token"}), \
             patch("travel_agent_api.services.usage.httpx.post", side_effect=httpx.ConnectError("private")), \
             self.assertLogs("travel_agent_api.services.usage", level="ERROR") as logs:
            persist_usage("identity", Usage(), "completed")
        self.assertIn("Salvataggio delle metriche non riuscito", " ".join(logs.output))
        self.assertNotIn("private", " ".join(logs.output))

    def test_openai_stream_exposes_usage_to_the_callback(self):
        events = [
            {"id": "test", "object": "chat.completion.chunk", "created": 1, "model": "gpt-4o",
             "choices": [{"index": 0, "delta": {"role": "assistant", "content": "Ciao"}, "finish_reason": None}]},
            {"id": "test", "object": "chat.completion.chunk", "created": 1, "model": "gpt-4o",
             "choices": [{"index": 0, "delta": {}, "finish_reason": "stop"}]},
            {"id": "test", "object": "chat.completion.chunk", "created": 1, "model": "gpt-4o",
             "choices": [], "usage": {"prompt_tokens": 20, "completion_tokens": 5, "total_tokens": 25,
                                      "prompt_tokens_details": {"cached_tokens": 10}}},
        ]
        body = "".join(f"data: {json.dumps(event)}\n\n" for event in events) + "data: [DONE]\n\n"
        client = httpx.Client(transport=httpx.MockTransport(
            lambda request: httpx.Response(200, text=body, headers={"content-type": "text/event-stream"}),
        ))
        self.addCleanup(client.close)
        model = ChatOpenAI(model_name="gpt-4o", api_key="test", stream_usage=True, http_client=client)
        usage = Usage()
        list(model.stream("Ciao", config={"callbacks": [usage]}))
        self.assertEqual((1, 20, 5, 10, 0), (
            usage.openai_calls, usage.input_tokens, usage.output_tokens,
            usage.cached_input_tokens, usage.openai_missing_usage,
        ))

    def test_callback_and_context_propagate_to_langgraph_tools(self):
        from langgraph.prebuilt import create_react_agent
        from travel_agent_api.services.agent_service import Agent

        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "cerca_luoghi", "args": {"query": "Roma"},
                "id": "search", "type": "tool_call",
            }], usage_metadata={"input_tokens": 10, "output_tokens": 2, "total_tokens": 12}),
            AIMessage(content="Risultati", usage_metadata={
                "input_tokens": 15, "output_tokens": 3, "total_tokens": 18,
            }),
        ])
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"), \
             patch("travel_agent_api.tools.places_finder.GoogleSearch") as search:
            search.return_value.get_dict.return_value = {"local_results": []}
            agent = Agent("identity")
            agent.agent_executor = create_react_agent(model, [cerca_luoghi])
            usage = Usage()
            with usage_scope(usage):
                list(agent.stream([{"type": "human", "content": "Cerca luoghi"}]))
        self.assertEqual(2, usage.openai_calls)
        self.assertEqual(1, usage.serpapi_calls)
        self.assertEqual(0, usage.openai_missing_usage)
        self.assertEqual((25, 5), (usage.input_tokens, usage.output_tokens))

    def test_nested_model_is_counted_by_the_parent_callback(self):
        from langgraph.prebuilt import create_react_agent
        from travel_agent_api.services.agent_service import Agent

        nested = FakeModel(responses=[AIMessage(content="ok", usage_metadata={
            "input_tokens": 6, "output_tokens": 2, "total_tokens": 8,
        })])

        @tool
        def extra_model(question: str) -> str:
            """Answer a question using another model."""
            return nested.invoke(question).content

        model = FakeModel(responses=[
            AIMessage(content="", tool_calls=[{
                "name": "extra_model", "args": {"question": "hello"},
                "id": "extra", "type": "tool_call",
            }], usage_metadata={"input_tokens": 10, "output_tokens": 2, "total_tokens": 12}),
            AIMessage(content="Risultati", usage_metadata={
                "input_tokens": 15, "output_tokens": 3, "total_tokens": 18,
            }),
        ])
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            agent = Agent("identity")
            agent.agent_executor = create_react_agent(model, [extra_model])
            usage = Usage()
            with usage_scope(usage):
                list(agent.stream([{"type": "human", "content": "Ciao"}]))
        self.assertEqual((3, 31, 7, 0), (
            usage.openai_calls, usage.input_tokens, usage.output_tokens, usage.openai_missing_usage,
        ))

    def test_stream_persists_metrics_for_the_authenticated_request(self):
        from langgraph.prebuilt import create_react_agent
        from travel_agent_api.services.agent_service import Agent

        model = FakeModel(responses=[AIMessage(content="Ciao", usage_metadata={
            "input_tokens": 4, "output_tokens": 1, "total_tokens": 5,
        })])
        with patch("travel_agent_api.services.agent_service.ChatOpenAI"), \
             patch("travel_agent_api.services.agent_service.create_react_agent"):
            agent = Agent("identity")
            agent.agent_executor = create_react_agent(model, [])
        payload = f"1.{int(time.time()) + 60}"
        signature = hmac.new(b"test-token", payload.encode(), hashlib.sha256).hexdigest()
        identity = f"{payload}.{signature}"
        with patch.dict(os.environ, {"INTERNAL_API_TOKEN": "test-token"}), \
             patch("travel_agent_api.routes.chat_router.Agent", return_value=agent), \
             patch("travel_agent_api.routes.chat_router.persist_usage") as persist:
            response = TestClient(app).post(
                "/chat/travel-agent/stream",
                json={"messages": [{"type": "human", "content": "Ciao"}]},
                headers={"X-Agent-Identity": identity},
            )
        self.assertEqual(200, response.status_code)
        self.assertEqual("done", json.loads(response.text.splitlines()[-1])["type"])
        saved_identity, usage, status = persist.call_args.args
        self.assertEqual(identity, saved_identity)
        self.assertEqual(("completed", 1, 4, 1), (
            status, usage.openai_calls, usage.input_tokens, usage.output_tokens,
        ))
