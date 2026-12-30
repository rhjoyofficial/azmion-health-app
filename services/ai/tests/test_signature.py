"""T42: nobody else gets an answer, and no answer can be taken for another one."""

import json
import uuid
from typing import Any

import httpx
import pytest

from app.adapters import practice
from app.signature import Secrets, SignedCall, answer_headers, body_hash, check_call, sign_call
from tests.support import NOW, SECRETS, SOUND, Caller, job, service

BODY = json.dumps(job()).encode()


@pytest.mark.parametrize(
    "changes",
    [
        {"signature": "0" * 64},
        {"signature": ""},
        {"signature": "\u00e9" * 64},
        {"timestamp": str(NOW - 61)},
        {"timestamp": str(NOW + 6)},
        {"timestamp": str(NOW + 60)},
        {"timestamp": ""},
        {"timestamp": "-5"},
        {"timestamp": "9" * 400},
        {"sent_to": "/v1/jobs?a=1"},
    ],
    ids=str,
)
def test_a_call_that_is_not_ours_is_refused(changes: dict[str, str]) -> None:
    with service(practice.adapter()) as caller:
        if changes.get("signature", "").startswith("\u00e9"):
            answer = caller.client.post(
                "/v1/jobs", content=BODY, headers=[(b"x-signature", b"\xe9" * 64), (b"x-timestamp", str(NOW).encode())]
            )
        else:
            answer = caller.send("POST", "/v1/jobs", BODY, **changes)
    refused(answer)


def refused(answer: httpx.Response) -> None:
    assert (answer.status_code, answer.json()) == (401, {"error": "bad_signature"})
    assert "x-signature" not in answer.headers


def test_a_signature_is_good_for_one_method_one_path_and_one_body() -> None:
    mine = str(uuid.uuid4())
    other = str(uuid.uuid4())
    empty = body_hash(b"")
    good = sign_call(SECRETS, "GET", f"/v1/jobs/{mine}", str(NOW), empty)
    with service(practice.adapter()) as caller:
        refused(caller.send("DELETE", f"/v1/jobs/{mine}", signature=good))
        refused(caller.send("GET", f"/v1/jobs/{other}", signature=good))
        answer = caller.send("POST", "/v1/jobs", BODY, sent_body=BODY.replace(b"there", b"where"))  # type: ignore[arg-type]
        assert (answer.status_code, answer.json()) == (401, {"error": "bad_signature"})


def test_a_call_is_good_for_a_minute_and_hardly_ahead() -> None:
    with service(practice.adapter()) as caller:
        for timestamp in (NOW - 60, NOW + 5):
            assert caller.send("GET", f"/v1/jobs/{uuid.uuid4()}", timestamp=str(timestamp)).status_code == 404


def is_ours(answer: httpx.Response, call: SignedCall, name: str) -> bool:
    expected: dict[str, Any] = answer_headers(SECRETS, call, name, answer.status_code, answer.content, int(answer.headers["x-timestamp"]))
    return bool(
        answer.headers["x-signature"] == expected["X-Signature"] and answer.headers["x-content-sha256"] == expected["X-Content-SHA256"]
    )


def call_of(method: str, path: str, body: bytes = b"") -> SignedCall:
    return SignedCall(sign_call(SECRETS, method, path, str(NOW), body_hash(body)), body_hash(body))


def test_every_answer_is_bound_to_its_call_and_its_job() -> None:
    wish = job()
    name = str(wish["id"])
    body = json.dumps(wish).encode()
    with service(practice.adapter()) as caller:
        answer = caller.send("POST", "/v1/jobs", body)
        call = call_of("POST", "/v1/jobs", body)
        assert is_ours(answer, call, name)
        assert not is_ours(answer, call, str(uuid.uuid4()))
        assert not is_ours(answer, call_of("GET", f"/v1/jobs/{name}"), name)
        for method, path, status in (
            ("GET", f"/v1/jobs/{name}", 200),
            ("DELETE", f"/v1/jobs/{name}", 204),
            ("GET", f"/v1/jobs/{name}", 404),
        ):
            answer = caller.send(method, path)
            assert answer.status_code == status
            assert is_ours(answer, call_of(method, path), name)


def test_nobody_without_the_secret_makes_us_read_a_body(monkeypatch: pytest.MonkeyPatch) -> None:
    def never(_: bytes) -> str:
        raise AssertionError

    with service(practice.adapter()) as caller:
        monkeypatch.setattr("app.main.body_hash", never)
        refused(caller.send("PUT", f"/v1/sounds/{uuid.uuid4()}", SOUND, signature="1" * 64))


def test_two_known_secrets_or_none() -> None:
    for request, answer in ((b"", b"a" * 40), (b"q" * 40, b"short"), (b"q" * 40, b"q" * 40)):
        with pytest.raises(ValueError, match="two different values"):
            Secrets(request, answer)


def test_a_known_example_for_the_other_side() -> None:
    """The same numbers stand in the PHP test of the client."""
    secrets = Secrets(b"request-secret-for-the-tests-0123456789", b"answer-secret-for-the-tests-01234567890")
    signature = sign_call(secrets, "POST", "/v1/jobs", "1798500000", body_hash(b'{"a":1}'))
    call = check_call(
        secrets,
        "POST",
        "/v1/jobs",
        {"x-timestamp": "1798500000", "x-content-sha256": body_hash(b'{"a":1}'), "x-signature": signature},
        1798500000,
    )
    assert call is not None
    answer = answer_headers(secrets, call, "0198c0de-0000-7000-8000-000000000001", 200, b"{}", 1798500001)
    assert (signature, answer["X-Signature"]) == KNOWN


KNOWN = (
    "cabd6f4903a0d499a81e240e9f59ad9ffbbec5e2aa59d73b9aa514dcd624f322",
    "053791a0d1a6a47d2f4ad996835d0ac36c7e57088ef265aff640327903a90533",
)


def test_the_caller_of_these_tests_signs_like_the_service(capsys: pytest.CaptureFixture[str]) -> None:
    del capsys
    with service(practice.adapter()) as caller:
        assert isinstance(caller, Caller)
        assert caller.ask(job())["status"] == "done"
