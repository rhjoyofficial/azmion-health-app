"""The log holds ids, codes and times (plan-WP-20, "Security")."""

import json
import uuid

import pytest

from app.adapters import practice
from app.adapters.contracts import Adapter
from app.store import Store
from testing import moody
from tests.support import PERSON, SOURCES, job, service

SECRET_WORDS = ("Fever for three days", "Penicillin", "Main problem")


def test_a_task_leaves_one_line_without_a_word_of_it(capfd: pytest.CaptureFixture[str]) -> None:
    wish = job("pre_visit_brief", {"person": PERSON, "sources": SOURCES})
    with service(practice.adapter()) as caller:
        caller.ask(wish)
        caller.send("POST", "/v1/jobs", json.dumps(wish | {"note": "Penicillin"}).encode())
    said = "".join(capfd.readouterr())
    line = json.loads(said.strip())
    assert line | {"ms": 0} == {"job": wish["id"], "kind": "pre_visit_brief", "status": "done", "error": None, "ms": 0}
    assert not any(word in said for word in SECRET_WORDS)


class Broken(Store):
    def find(self, job: uuid.UUID, content_hash: str | None = None) -> None:
        raise RuntimeError(moody.WORDS_OF_A_PATIENT + str(job) + str(content_hash))


@pytest.mark.parametrize("adapter", [practice.adapter()])
def test_a_fault_of_our_own_leaves_only_its_name(adapter: Adapter, capfd: pytest.CaptureFixture[str]) -> None:
    with service(adapter, store=Broken()) as caller:
        answer = caller.post(job())
    assert (answer.status_code, answer.text) == (500, "Internal Server Error")
    said = "".join(capfd.readouterr())
    assert moody.WORDS_OF_A_PATIENT not in said
    assert "RuntimeError" in said
