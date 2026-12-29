"""Sounds: counted while they come in, one for one task, gone with the task."""

import uuid

import pytest

from app.adapters import practice
from app.sounds import MAX_BYTES, is_sound
from app.store import KEEP_SOUND_SECONDS, MOST_SOUND_BYTES, Store
from testing import moody
from tests.support import PERSON, SOUND, job, service

VOICE = {"person": PERSON, "seconds": 20}


@pytest.mark.parametrize(
    ("head", "expected"),
    [
        (b"OggS", True),
        (b"\x1a\x45\xdf\xa3", True),
        (b"ID3\x04", True),
        (b"RIFF\x00\x00\x00\x00WAVE", True),
        (b"\x00\x00\x00\x20ftypM4A ", True),
        (b"\xff\xf1\x50\x80", True),
        (b"RIFF\x00\x00\x00\x00AVI ", False),
        (b"%PDF-1.7", False),
        (b"<html>", False),
        (b"\x89PNG", False),
        (b"PK\x03\x04", False),
    ],
)
def test_the_first_bytes_say_what_it_is(head: bytes, expected: bool) -> None:
    assert is_sound(head + bytes(40)) is expected


def test_almost_nothing_is_no_sound() -> None:
    assert not is_sound(b"")
    assert not is_sound(b"OggS")


def test_a_sound_waits_for_its_task_and_is_gone_with_it() -> None:
    store = Store()
    wish = job("voice_note_summary", VOICE)
    name = uuid.UUID(str(wish["id"]))
    with service(practice.adapter(), store=store) as caller:
        assert caller.post(wish).json() == {"error": "no_sound"}
        for _ in range(2):
            assert caller.send("PUT", f"/v1/sounds/{name}", SOUND).status_code == 204
        assert caller.send("PUT", f"/v1/sounds/{name}", SOUND + b"1").json() == {"error": "other_content"}
        assert store.has_sound(name)
        assert caller.ask(wish)["status"] == "done"
        assert not store.has_sound(name)
        assert caller.ask(wish)["status"] == "done", "asked again, it answers from what it knows"


def test_a_sound_that_is_too_big_is_not_read_to_its_end() -> None:
    with service(practice.adapter()) as caller:
        path = f"/v1/sounds/{uuid.uuid4()}"
        assert caller.send("PUT", path, b"OggS" + bytes(MAX_BYTES - 4)).status_code == 204
        answer = caller.send("PUT", path, b"OggS" + bytes(MAX_BYTES - 3))
        assert (answer.status_code, answer.json()) == (413, {"error": "too_big"})


def test_a_file_that_is_no_sound_is_refused() -> None:
    with service(practice.adapter()) as caller:
        answer = caller.send("PUT", f"/v1/sounds/{uuid.uuid4()}", b"%PDF-1.7" + bytes(100))
        assert (answer.status_code, answer.json()) == (422, {"error": "not_a_sound"})


def test_a_sound_nobody_came_for_is_forgotten_and_the_memory_ends_somewhere() -> None:
    now = [0.0]
    store = Store(lambda: now[0])
    with service(practice.adapter(), store=store) as caller:
        big = b"OggS" + bytes(MAX_BYTES - 4)
        names = [uuid.uuid4() for _ in range(MOST_SOUND_BYTES // MAX_BYTES + 1)]
        said = [caller.send("PUT", f"/v1/sounds/{name}", big).status_code for name in names]
        assert said == [204] * (len(names) - 1) + [503]
        now[0] = KEEP_SOUND_SECONDS + 1.0
        assert not store.has_sound(names[0])
        assert caller.send("PUT", f"/v1/sounds/{names[-1]}", big).status_code == 204


def test_a_sound_in_which_nothing_is_heard_is_a_bad_sound() -> None:
    with service(moody.adapter()) as caller:
        answer = caller.ask(job("voice_note_summary", VOICE, prompt_version="voice-1+deaf"), SOUND)
    assert (answer["status"], answer["error"]) == ("failed", "bad_sound")
