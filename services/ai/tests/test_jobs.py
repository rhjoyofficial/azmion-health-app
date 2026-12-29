"""The life of a task: 200, 202, 404 after a new start, twice the same, stopped, too much, and every kind of bad answer."""

import json
import time
import uuid

import pytest

from app.adapters import practice
from app.store import MOST_OPEN, Store
from testing import moody
from testing.moody import WORDS_OF_A_PATIENT
from tests.support import PERSON, SOUND, SOURCES, Caller, fits, job, service

BRIEF = {"person": PERSON, "sources": SOURCES}
VOICE = {"person": PERSON, "seconds": 20}


def until_done(caller: Caller, name: object) -> dict[str, object]:
    for _ in range(100):
        answer = caller.send("GET", f"/v1/jobs/{name}")
        if answer.status_code == 200:
            found: dict[str, object] = answer.json()
            return found
        assert answer.status_code == 202
        fits("JobAnswer", answer.json())
        time.sleep(0.02)
    raise AssertionError


def test_a_slow_task_is_asked_for_again() -> None:
    with service(moody.adapter(0.2), wait_seconds=0.01) as caller:
        wish = job("pre_visit_brief", BRIEF, prompt_version="brief-1+slow")
        first = caller.post(wish)
        assert (first.status_code, first.json()["status"]) == (202, "running")
        assert until_done(caller, wish["id"])["status"] == "done"


def test_the_same_task_twice_is_one_task() -> None:
    with service(moody.adapter(0.2), wait_seconds=0.01) as caller:
        wish = job("pre_visit_brief", BRIEF, prompt_version="brief-1+slow")
        assert [caller.post(wish).status_code for _ in range(3)] == [202, 202, 202]
        done = until_done(caller, wish["id"])
        assert caller.post(wish).json() == done
        other = caller.post(wish | {"language": "en"})
        assert (other.status_code, other.json()) == (409, {"error": "other_content"})


def test_a_service_that_started_anew_knows_nothing() -> None:
    wish = job()
    with service(practice.adapter()) as caller:
        caller.ask(wish)
    with service(practice.adapter()) as caller:
        answer = caller.send("GET", f"/v1/jobs/{wish['id']}")
        assert (answer.status_code, answer.json()) == (404, {"error": "unknown_job"})
        assert caller.ask(wish)["status"] == "done"


@pytest.mark.parametrize(
    ("mood", "code"), [("half", "bad_answer"), ("wrong", "bad_answer"), ("broken", "adapter_failed"), ("silent", "timeout")]
)
def test_a_bad_answer_becomes_a_code(mood: str, code: str, capsys: pytest.CaptureFixture[str]) -> None:
    with service(moody.adapter()) as caller:
        answer = caller.ask(job("pre_visit_brief", BRIEF, prompt_version=f"brief-1+{mood}", limit_seconds=1))
    assert (answer["status"], answer["error"], answer["result"]) == ("failed", code, None)
    assert WORDS_OF_A_PATIENT not in json.dumps(answer) + "".join(capsys.readouterr())


def test_a_task_that_failed_still_says_what_it_cost() -> None:
    with service(moody.adapter()) as caller:
        answer = caller.ask(job("voice_note_summary", VOICE, prompt_version="voice-1+half"), SOUND)
    assert answer["error"] == "bad_answer"
    assert answer["usage"]["audio_seconds"] == 20


def test_a_task_can_be_stopped_and_is_then_unknown() -> None:
    with service(moody.adapter(), wait_seconds=0.01) as caller:
        wish = job("pre_visit_brief", BRIEF, prompt_version="brief-1+silent", limit_seconds=600)
        assert caller.post(wish).status_code == 202
        for _ in range(2):
            assert caller.send("DELETE", f"/v1/jobs/{wish['id']}").status_code == 204
        assert caller.send("GET", f"/v1/jobs/{wish['id']}").status_code == 404


def test_more_tasks_than_it_can_hold_are_sent_away() -> None:
    with service(moody.adapter(), wait_seconds=0) as caller:
        wishes = [job("pre_visit_brief", BRIEF, prompt_version="brief-1+silent", limit_seconds=600) for _ in range(MOST_OPEN + 1)]
        said = [caller.post(wish).status_code for wish in wishes]
        assert said == [202] * MOST_OPEN + [503]
        caller.send("DELETE", f"/v1/jobs/{wishes[0]['id']}")
        assert caller.post(wishes[-1]).status_code == 202


def test_answers_are_forgotten_after_a_while() -> None:
    now = [0.0]
    with service(practice.adapter(), store=Store(lambda: now[0])) as caller:
        wish = job()
        caller.ask(wish)
        now[0] = 599.0
        assert caller.send("GET", f"/v1/jobs/{wish['id']}").status_code == 200
        now[0] = 601.0
        assert caller.send("GET", f"/v1/jobs/{wish['id']}").status_code == 404


@pytest.mark.parametrize(
    "change",
    [
        {"kind": "patient_chat_answer"},
        {"case": "0198c0de-0000-7000-8000-000000000001"},
        {"limit_seconds": 0},
        {"limit_seconds": "5"},
        {"name": "Rahima"},
        {"inputs": {"person": PERSON | {"phone": "017"}, "sources": SOURCES}},
        {"inputs": {"person": PERSON, "sources": []}},
        {"inputs": {"sentence": "a form of another kind"}},
    ],
    ids=str,
)
def test_what_does_not_fit_the_form_is_refused_without_a_word_of_it(change: dict[str, object]) -> None:
    with service(practice.adapter()) as caller:
        answer = caller.send("POST", "/v1/jobs", json.dumps(job("pre_visit_brief", BRIEF) | change).encode())
        assert (answer.status_code, answer.json()) == (422, {"error": "bad_request"})
        assert caller.send("POST", "/v1/jobs", b"{").json() == {"error": "bad_request"}


def test_an_ai_that_is_not_there_is_not_asked() -> None:
    with service(practice.adapter()) as caller:
        answer = caller.post(job(adapter="test_vendor"))
    assert (answer.status_code, answer.json()) == (422, {"error": "unknown_adapter"})


def test_a_task_name_is_a_uuid_and_nothing_else() -> None:
    with service(practice.adapter()) as caller:
        for name in ("1", str(uuid.uuid4()).upper(), "..%2f..%2fetc"):
            assert caller.client.get(f"/v1/jobs/{name}").status_code in {401, 404}
        assert caller.send("GET", "/v1/jobs/1").status_code == 404
