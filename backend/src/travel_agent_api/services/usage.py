import logging
import os
from contextlib import contextmanager
from contextvars import ContextVar
from threading import Lock
from uuid import uuid4

import httpx
from langchain_core.callbacks import BaseCallbackHandler

logger = logging.getLogger(__name__)
_current_usage: ContextVar["Usage | None"] = ContextVar("usage", default=None)


class Usage(BaseCallbackHandler):
    """Counts provider requests and available token usage, without storing content."""

    def __init__(self):
        super().__init__()
        self.request_id = str(uuid4())
        self._lock = Lock()
        self._runs = set()
        self._active = set()
        self.openai_calls = 0
        self.openai_failed = 0
        self.openai_missing_usage = 0
        self.input_tokens = 0
        self.output_tokens = 0
        self.cached_input_tokens = 0
        self.serpapi_calls = 0
        self.serpapi_failed = 0

    def _start(self, run_id):
        with self._lock:
            if run_id not in self._runs:
                self._runs.add(run_id)
                self._active.add(run_id)
                self.openai_calls += 1

    def on_llm_start(self, serialized, prompts, *, run_id, **kwargs):
        self._start(run_id)

    def on_chat_model_start(self, serialized, messages, *, run_id, **kwargs):
        self._start(run_id)

    def on_llm_end(self, response, *, run_id, **kwargs):
        usage = None
        if response.generations and response.generations[0]:
            message = getattr(response.generations[0][0], "message", None)
            usage = getattr(message, "usage_metadata", None)
        if not usage and response.llm_output:
            raw = response.llm_output.get("token_usage")
            if isinstance(raw, dict):
                usage = {
                    "input_tokens": raw.get("prompt_tokens"),
                    "output_tokens": raw.get("completion_tokens"),
                    "input_token_details": {"cache_read": (raw.get("prompt_tokens_details") or {}).get("cached_tokens", 0)},
                }
        with self._lock:
            if run_id not in self._active:
                return
            self._active.remove(run_id)
            if not isinstance(usage, dict) or not isinstance(usage.get("input_tokens"), int) or not isinstance(usage.get("output_tokens"), int):
                self.openai_missing_usage += 1
                return
            self.input_tokens += usage["input_tokens"]
            self.output_tokens += usage["output_tokens"]
            details = usage.get("input_token_details") or {}
            self.cached_input_tokens += details.get("cache_read", 0) or 0

    def on_llm_error(self, error, *, run_id, **kwargs):
        with self._lock:
            if run_id not in self._active:
                return
            self._active.remove(run_id)
            self.openai_failed += 1
            self.openai_missing_usage += 1

    def serp_started(self):
        with self._lock:
            self.serpapi_calls += 1

    def serp_failed(self):
        with self._lock:
            self.serpapi_failed += 1

    def payload(self, status: str) -> dict:
        with self._lock:
            return {
                "request_id": self.request_id, "status": status,
                "openai_calls": self.openai_calls, "openai_failed": self.openai_failed,
                "openai_missing_usage": self.openai_missing_usage + len(self._active),
                "input_tokens": self.input_tokens, "output_tokens": self.output_tokens,
                "cached_input_tokens": self.cached_input_tokens,
                "serpapi_calls": self.serpapi_calls, "serpapi_failed": self.serpapi_failed,
            }


@contextmanager
def usage_scope(usage: Usage):
    token = _current_usage.set(usage)
    try:
        yield
    finally:
        _current_usage.reset(token)


def current_usage() -> Usage | None:
    return _current_usage.get()


def serp_result(search):
    usage = current_usage()
    if usage:
        usage.serp_started()
    try:
        result = search.get_dict()
    except Exception:
        if usage:
            usage.serp_failed()
        raise
    if usage and isinstance(result, dict) and "error" in result:
        usage.serp_failed()
    return result


def persist_usage(identity: str, usage: Usage, status: str):
    url = os.getenv("LARAVEL_API_URL", "http://127.0.0.1:8002/api/internal")
    try:
        response = httpx.post(
            f"{url}/usage", json=usage.payload(status),
            headers={"X-Internal-Token": os.environ["INTERNAL_API_TOKEN"], "X-Agent-Identity": identity},
            timeout=3.0,
        )
        response.raise_for_status()
    except (httpx.HTTPError, httpx.InvalidURL, KeyError) as exc:
        logger.error("Salvataggio delle metriche non riuscito (%s).", type(exc).__name__)
