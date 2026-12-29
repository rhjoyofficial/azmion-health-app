"""A caller that signs as our server does, and holds every answer against openapi.yaml."""

import json
import uuid
from collections.abc import Iterator, Mapping
from contextlib import contextmanager
from functools import cache
from pathlib import Path
from typing import Any

import httpx
import yaml
from fastapi.testclient import TestClient
from jsonschema import Draft202012Validator

from app.adapters.contracts import Adapter
from app.main import Service, create_app
from app.signature import Secrets, body_hash, sign_call
from app.store import Store

NOW = 1_798_500_000
SECRETS = Secrets(b"q" * 40, b"a" * 40)
SOUND = b"OggS" + bytes(200)
CONTRACT = Path(__file__).resolve().parents[1] / "openapi.yaml"

PERSON = {"age_band": "18_to_39", "sex": "female"}
SOURCES = [
    {"ref": "s1", "type": "form_field", "label": "Main problem", "text": "Fever for three days"},
    {"ref": "s2", "type": "allergy", "label": "Allergy", "text": "Penicillin"},
    {"ref": "s3", "type": "form_field", "label": "Are you pregnant?", "text": ""},
]


@cache
def contract() -> dict[str, Any]:
    loaded: dict[str, Any] = yaml.safe_load(CONTRACT.read_text(encoding="utf-8"))
    return loaded


def _as_json_schema(part: Any) -> Any:
    """OpenAPI 3.0 says nullable where JSON Schema says "or null"."""
    if isinstance(part, list):
        return [_as_json_schema(one) for one in part]
    if not isinstance(part, dict):
        return part
    plain = {key: _as_json_schema(value) for key, value in part.items() if key != "nullable"}
    return {"anyOf": [plain, {"type": "null"}]} if part.get("nullable") is True else plain


def fits(name: str, value: object) -> None:
    errors = [error.message for error in _validator(name).iter_errors(value)]
    assert errors == [], f"{name}: {errors}"


@cache
def _validator(name: str) -> Draft202012Validator:
    schemas = _as_json_schema(contract()["components"]["schemas"])
    return Draft202012Validator({"$ref": f"#/components/schemas/{name}", "components": {"schemas": schemas}})


def job(kind: str = "evaluation", inputs: Mapping[str, object] | None = None, **changes: object) -> dict[str, object]:
    wish: dict[str, object] = {
        "id": str(uuid.uuid4()),
        "kind": kind,
        "adapter": "fake",
        "prompt_version": "test-1",
        "language": "bn",
        "case": "00000000000000a1",
        "limit_seconds": 5,
        "inputs": dict(inputs or {"sentence": "are you there"}),
    }
    return wish | changes


class Caller:
    def __init__(self, client: TestClient) -> None:
        self.client = client

    def send(self, method: str, path: str, body: bytes = b"", **changes: str) -> httpx.Response:
        timestamp = changes.get("timestamp", str(NOW))
        content_hash = changes.get("content_hash", body_hash(body))
        signature = changes.get("signature", sign_call(SECRETS, method, path, timestamp, content_hash))
        headers = {"X-Timestamp": timestamp, "X-Content-SHA256": content_hash, "X-Signature": signature}
        answer: httpx.Response = self.client.request(
            method, changes.get("sent_to", path), content=changes.get("sent_body", body), headers=headers
        )
        return answer

    def post(self, wish: Mapping[str, object]) -> httpx.Response:
        fits("JobRequest", dict(wish))
        return self.send("POST", "/v1/jobs", json.dumps(wish).encode())

    def ask(self, wish: Mapping[str, object], sound: bytes | None = None) -> dict[str, Any]:
        """The whole way: bring the sound, give the task, take the answer."""
        if sound is not None:
            assert self.send("PUT", f"/v1/sounds/{wish['id']}", sound).status_code == 204
        answer = self.post(wish)
        assert answer.status_code == 200, answer.text
        content: dict[str, Any] = answer.json()
        fits("JobAnswer", content)
        assert content["id"] == wish["id"]
        return content


@contextmanager
def service(adapter: Adapter, *, wait_seconds: float = 5.0, store: Store | None = None, started: Service | None = None) -> Iterator[Caller]:
    # It began a minute before NOW, so the whole life of a signature can be tried.
    app = create_app(started or Service(SECRETS, {adapter.key: adapter}, store or Store(), wait_seconds, lambda: float(NOW), NOW - 100))
    with TestClient(app) as client:
        yield Caller(client)
