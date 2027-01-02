"""The same tests for every AI there is (plan-WP-20 decision 4). A new adapter is one more line in ADAPTERS."""

from collections.abc import Callable
from typing import Any

import pytest

from app.adapters import practice
from app.adapters.contracts import Adapter
from testing import moody
from tests.support import PERSON, SOUND, SOURCES, job, service

ADAPTERS: dict[str, Callable[[], Adapter]] = {"practice": practice.adapter, "practice, test image": moody.adapter}

LINES = [{"n": 40_000 + n, "speaker": line.speaker, "text": line.text} for n, line in enumerate(practice.script_for("a1").talk)]
INPUTS: dict[str, dict[str, Any]] = {
    "voice_note_summary": {"person": PERSON, "seconds": 30},
    "pre_visit_brief": {"person": PERSON, "sources": SOURCES},
    "transcribe_track": {"speaker": "patient", "piece": 0, "seconds": 300},
    "soap_draft": {"person": PERSON, "lines": LINES, "sources": SOURCES},
    "rx_draft": {"person": PERSON, "lines": LINES, "sources": SOURCES},
    "care_plan_draft": {"person": PERSON, "lines": LINES, "sources": SOURCES},
    "evaluation": {"sentence": "are you there"},
}


@pytest.fixture(params=list(ADAPTERS))
def adapter(request: pytest.FixtureRequest) -> Adapter:
    return ADAPTERS[request.param]()


@pytest.mark.parametrize("kind", INPUTS)
@pytest.mark.parametrize("language", ["bn", "en"])
def test_every_kind_is_answered_in_our_form(adapter: Adapter, kind: str, language: str) -> None:
    sound = SOUND if kind in {"voice_note_summary", "transcribe_track"} else None
    with service(adapter) as caller:
        answer = caller.ask(job(kind, INPUTS[kind], language=language), sound)
    assert (answer["status"], answer["error"]) == ("done", None)
    assert answer["usage"]["model"] != ""
    assert answer["usage"]["audio_seconds"] == (INPUTS[kind]["seconds"] if sound else 0)


def test_a_brief_names_only_sources_it_was_given(adapter: Adapter) -> None:
    with service(adapter) as caller:
        lines = caller.ask(job("pre_visit_brief", INPUTS["pre_visit_brief"]))["result"]["lines"]
    named = {ref for line in lines for ref in line["source_refs"]}
    assert named <= {"s1", "s2", "s3"}
    assert all(line["source_refs"] for line in lines)


@pytest.mark.parametrize("kind", ["soap_draft", "rx_draft", "care_plan_draft"])
def test_a_draft_names_only_lines_it_was_given(adapter: Adapter, kind: str) -> None:
    with service(adapter) as caller:
        items = caller.ask(job(kind, INPUTS[kind]))["result"]["items"]
    assert items
    assert {n for item in items for n in item["source_lines"]} <= {line["n"] for line in LINES}
