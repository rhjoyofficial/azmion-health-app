"""What is held in memory ends by itself, is counted, and stays away once it was deleted (review of e7e3fc7f9, plan-WP-20 decision 2)."""

import asyncio
import contextlib
import json
import sys
import uuid
from collections.abc import Awaitable, Callable
from dataclasses import dataclass
from typing import Any

import pytest
from starlette.types import Message, Scope

from app.adapters import practice
from app.contract import JobAnswer
from app.main import Service, create_app
from app.signature import BODY_SECONDS, LEAD_SECONDS, VALID_SECONDS, SignedCall, answer_headers, body_hash, sign_call
from app.sounds import MAX_BYTES
from app.store import KEEP_ANSWER_SECONDS, KEEP_GONE_SECONDS, KEEP_SOUND_SECONDS, MOST_BYTES, MOST_SOUND_BYTES, Busy, Gone, Store
from testing import moody
from tests.support import NOW, PERSON, SECRETS, SOUND, SOURCES, Caller, job, service

VOICE = {"person": PERSON, "seconds": 20}
BRIEF = {"person": PERSON, "sources": SOURCES}


@dataclass(eq=False)
class Due:
    at: float
    do: Callable[[], object]
    is_off: bool = False

    def cancel(self) -> None:
        self.is_off = True


class Later:
    """The timer of the store, moved by hand. Nobody calls the service while it moves."""

    def __init__(self) -> None:
        self.now = 0.0
        self.due: list[Due] = []

    def __call__(self, seconds: float, do: Callable[[], object]) -> Due:
        self.due.append(Due(self.now + seconds, do))
        return self.due[-1]

    def move(self, seconds: float) -> None:
        self.now += seconds
        for one in [one for one in self.due if one.at <= self.now]:
            self.due.remove(one)
            if not one.is_off:
                one.do()

    def waiting(self) -> int:
        return sum(not one.is_off for one in self.due)


def put(caller: Caller, name: object, sound: bytes = SOUND) -> int:
    return caller.send("PUT", f"/v1/sounds/{name}", sound).status_code


def delete(caller: Caller, name: object) -> int:
    return caller.send("DELETE", f"/v1/jobs/{name}").status_code


# 1. Nothing outlives its time, also when nobody calls.


def test_a_sound_nobody_came_for_is_gone_without_a_further_call() -> None:
    later = Later()
    store = Store(later)
    with service(practice.adapter(), store=store) as caller:
        assert put(caller, uuid.uuid4()) == 204
        later.move(KEEP_SOUND_SECONDS - 1)
        assert store.counts() == (1, 0, len(SOUND))
        later.move(1)
        assert store.counts() == (0, 0, 0)


def test_an_answer_nobody_fetched_is_gone_without_a_further_call() -> None:
    later = Later()
    store = Store(later)
    with service(practice.adapter(), store=store) as caller:
        caller.ask(job("voice_note_summary", VOICE), SOUND)
        assert store.counts() == (0, 1, 0)
        later.move(KEEP_ANSWER_SECONDS)
        assert store.counts() == (0, 0, 0)
        assert later.waiting() == 0


def test_the_time_of_an_answer_begins_when_the_work_ends() -> None:
    async def story() -> None:
        later = Later()
        store = Store(later)
        end = asyncio.Event()
        name = uuid.uuid4()

        async def work(_: bytes | None) -> JobAnswer:
            await end.wait()
            return JobAnswer(id=name, status="done")

        task = store.start(name, "hash", work, store.reserve(MOST_BYTES))
        await asyncio.sleep(0)
        later.move(KEEP_ANSWER_SECONDS * 3)
        assert store.find(name) is task
        end.set()
        await task
        await asyncio.sleep(0)
        later.move(KEEP_ANSWER_SECONDS - 1)
        assert store.find(name) is task
        later.move(1)
        assert store.find(name) is None

    asyncio.run(story())


def test_the_real_timer_works_too() -> None:
    async def story() -> None:
        store = Store(keep_sound_seconds=0.02)
        room = store.reserve(MOST_SOUND_BYTES)
        room.grow(len(SOUND))
        store.put_sound(uuid.uuid4(), SOUND, "hash", room)
        assert store.counts() == (1, 0, len(SOUND))
        await asyncio.sleep(0.1)
        assert store.counts() == (0, 0, 0)

    asyncio.run(story())


def test_no_timer_is_left_behind_by_what_was_fetched_and_deleted() -> None:
    later = Later()
    store = Store(later)
    with service(practice.adapter(), store=store) as caller:
        wish = job("voice_note_summary", VOICE)
        caller.ask(wish, SOUND)
        assert delete(caller, wish["id"]) == 204
        assert later.waiting() == 1, "only the memory of the deleted id"
        later.move(KEEP_GONE_SECONDS)
        assert later.waiting() == 0


# 2. One account of bytes, and it ends at nothing.


@pytest.mark.parametrize("mood", ["", "+half", "+broken", "+silent", "+deaf"])
def test_the_bytes_of_a_task_are_given_back_once_however_it_ends(mood: str) -> None:
    store = Store(Later())
    with service(moody.adapter(), store=store) as caller:
        for _ in range(2):
            answer = caller.ask(job("voice_note_summary", VOICE, prompt_version=f"voice-1{mood}", limit_seconds=1), SOUND)
            assert answer["status"] == ("failed" if mood else "done")
            assert store.counts()[2] == 0


def test_a_running_task_still_counts_its_sound_and_its_words_until_it_is_stopped() -> None:
    store = Store(Later())
    with service(moody.adapter(), wait_seconds=0.01, store=store) as caller:
        wish = job("voice_note_summary", VOICE, prompt_version="voice-1+silent", limit_seconds=30)
        assert put(caller, wish["id"]) == 204
        assert caller.post(wish).status_code == 202
        assert store.counts() == (0, 1, len(SOUND) + len(json.dumps(wish)))
        assert delete(caller, wish["id"]) == 204
        assert store.counts() == (0, 0, 0)


def test_sounds_of_running_tasks_leave_no_room_for_more() -> None:
    store = Store(Later())
    big = b"OggS" + bytes(MAX_BYTES - 4)
    # The words of the tasks count too, so the last whole sound does not fit any more.
    most = MOST_SOUND_BYTES // MAX_BYTES - 1
    with service(moody.adapter(), wait_seconds=0, store=store) as caller:
        wishes = [job("voice_note_summary", VOICE, prompt_version="voice-1+silent", limit_seconds=30) for _ in range(most + 1)]
        for wish in wishes[:most]:
            assert put(caller, wish["id"], big) == 204
            assert caller.post(wish).status_code == 202, "a full house still takes the task whose sound is already here"
        assert put(caller, wishes[-1]["id"], big) == 503
        assert delete(caller, wishes[0]["id"]) == 204
        assert put(caller, wishes[-1]["id"], big) == 204
        for wish in wishes[1:]:
            delete(caller, wish["id"])
        assert store.counts() == (0, 0, 0)


@pytest.mark.parametrize("refusal", ["no sound", "too big", "other body", "same again", "bad form"])
def test_what_was_refused_holds_nothing(refusal: str) -> None:
    store = Store(Later())
    name = uuid.uuid4()
    path = f"/v1/sounds/{name}"
    held = 0
    with service(practice.adapter(), store=store) as caller:
        match refusal:
            case "no sound":
                assert put(caller, name, b"%PDF-1.7" + bytes(100)) == 422
            case "too big":
                assert put(caller, name, b"OggS" + bytes(MAX_BYTES)) == 413
            case "other body":
                assert caller.send("PUT", path, SOUND, content_hash=body_hash(b"else")).status_code == 401
            case "same again":
                assert [put(caller, name), put(caller, name), put(caller, name, SOUND + b"1")] == [204, 204, 409]
                held = len(SOUND)
            case "bad form":
                assert caller.send("POST", "/v1/jobs", b"{}").status_code == 422
    assert store.counts()[2] == held


def raw_call(path: str, body: bytes, method: str = "PUT") -> Scope:
    timestamp = str(NOW)
    signature = sign_call(SECRETS, method, path, timestamp, body_hash(body))
    headers = {"x-timestamp": timestamp, "x-content-sha256": body_hash(body), "x-signature": signature}
    return {
        "type": "http",
        "asgi": {"version": "3.0"},
        "http_version": "1.1",
        "method": method,
        "scheme": "http",
        "path": path,
        "raw_path": path.encode(),
        "query_string": b"",
        "root_path": "",
        "headers": [(key.encode(), value.encode()) for key, value in headers.items()],
        "client": ("test", 1),
        "server": ("test", 80),
    }


def upload(store: Store, end: str) -> list[int]:
    """Half of a sound comes in; then the line breaks, or the whole call is cancelled. What the account said on the way."""
    app = create_app(Service(SECRETS, {practice.KEY: practice.adapter()}, store, 0, lambda: float(NOW), NOW - 100))
    seen: list[int] = []

    async def story() -> None:
        steps = 0
        half = asyncio.Event()

        async def receive() -> Message:
            nonlocal steps
            steps += 1
            if steps == 1:
                return {"type": "http.request", "body": SOUND, "more_body": True}
            seen.append(store.counts()[2])
            half.set()
            if end == "the line breaks":
                return {"type": "http.disconnect"}
            await asyncio.Event().wait()
            raise AssertionError

        async def send(_: Message) -> None:
            return

        call = asyncio.create_task(as_coroutine(app(raw_call(f"/v1/sounds/{uuid.uuid4()}", SOUND * 2), receive, send)))
        await half.wait()
        if end == "cancelled":
            call.cancel()
        with contextlib.suppress(asyncio.CancelledError):
            await call
        seen.append(store.counts()[2])

    asyncio.run(story())
    return seen


async def as_coroutine(work: Awaitable[Any]) -> None:
    await work


@pytest.mark.parametrize("end", ["the line breaks", "cancelled"])
def test_an_upload_counts_while_it_comes_in_and_not_after_it_broke_off(end: str) -> None:
    assert upload(Store(Later()), end) == [len(SOUND), 0]


def test_bytes_are_given_back_only_once_and_never_beyond_the_end() -> None:
    store = Store(Later())
    one, other = store.reserve(100), store.reserve(100)
    one.grow(60)
    other.grow(40)
    with pytest.raises(Busy):
        other.grow(1)
    assert store.counts()[2] == 100
    for _ in range(3):
        one.give_back()
    assert store.counts()[2] == 40


def test_the_sound_itself_is_let_go_with_the_account() -> None:
    async def story() -> None:
        store = Store(Later())
        sound = b"OggS" + bytes(5000)
        before = sys.getrefcount(sound)
        name = uuid.uuid4()
        room = store.reserve(MOST_SOUND_BYTES)
        room.grow(len(sound))
        store.put_sound(name, sound, "hash", room)

        async def work(given: bytes | None) -> JobAnswer:
            assert given is sound
            return JobAnswer(id=name, status="done")

        await store.start(name, "hash", work, store.reserve(MOST_BYTES))
        await asyncio.sleep(0)
        assert sys.getrefcount(sound) == before

    asyncio.run(story())


# 3. What was deleted stays deleted, also when somebody sends an old call again.


def deleted(caller: Caller) -> dict[str, object]:
    wish = job("voice_note_summary", VOICE)
    caller.ask(wish, SOUND)
    assert delete(caller, wish["id"]) == 204
    return wish


def test_an_old_call_does_not_bring_a_deleted_task_back() -> None:
    later = Later()
    store = Store(later)
    with service(practice.adapter(), store=store) as caller:
        wish = deleted(caller)
        for _ in range(2):
            sound = caller.send("PUT", f"/v1/sounds/{wish['id']}", SOUND)
            task = caller.post(wish)
            assert (sound.status_code, sound.json()) == (410, {"error": "forgotten"})
            assert (task.status_code, task.json()) == (410, {"error": "forgotten"})
            later.move(VALID_SECONDS + LEAD_SECONDS)
        assert store.counts() == (0, 0, 0)


def test_a_task_that_was_deleted_before_it_came_does_not_begin() -> None:
    """ "AI off" may overtake the task on its way."""
    with service(practice.adapter()) as caller:
        wish = job("pre_visit_brief", BRIEF)
        assert delete(caller, wish["id"]) == 204
        assert caller.post(wish).json() == {"error": "forgotten"}


def test_the_deleted_id_is_remembered_longer_than_any_old_call_can_matter() -> None:
    """Signed a little ahead, sent at the last second, its body as slow as it may be. Nobody changes one of these numbers alone."""
    assert VALID_SECONDS + LEAD_SECONDS + BODY_SECONDS < KEEP_GONE_SECONDS
    assert Service(SECRETS, {}, Store()).body_seconds == BODY_SECONDS


class SlowCall:
    """A call whose head came long ago: somebody holds the body back, or lets it drip."""

    def __init__(self, store: Store, *, body_seconds: float = 5.0) -> None:
        self.now = float(NOW)
        self.store = store
        self.service = Service(SECRETS, {practice.KEY: practice.adapter()}, store, 0, lambda: self.now, NOW - 100, body_seconds)

    def send(self, method: str, path: str, body: bytes, receive: Callable[[], Awaitable[Message]]) -> tuple[int, dict[str, str], bytes]:
        parts: list[Message] = []

        async def sent(part: Message) -> None:
            parts.append(part)

        async def story() -> None:
            async with asyncio.timeout(3):
                await create_app(self.service)(raw_call(path, body, method), receive, sent)

        asyncio.run(story())
        head = {key.decode(): value.decode() for key, value in parts[0]["headers"]}
        return parts[0]["status"], head, b"".join(part.get("body", b"") for part in parts[1:])


def doors(name: object) -> list[tuple[str, str, bytes]]:
    return [("PUT", f"/v1/sounds/{name}", SOUND), ("POST", "/v1/jobs", json.dumps(job(id=str(name))).encode())]


@pytest.mark.parametrize("door", [0, 1], ids=["sound", "task"])
@pytest.mark.parametrize("way", ["says nothing more", "drips"])
def test_a_body_has_one_time_limit_from_its_first_to_its_last_byte(door: int, way: str) -> None:
    store = Store(Later())
    slow = SlowCall(store, body_seconds=0.1)
    method, path, body = doors(uuid.uuid4())[door]
    held: list[int] = []

    async def receive() -> Message:
        held.append(store.counts()[2])
        await asyncio.sleep(0.02 if way == "drips" or len(held) == 1 else 60)
        return {"type": "http.request", "body": body[len(held) - 1 : len(held)], "more_body": True}

    status, head, content = slow.send(method, path, body, receive)
    assert (status, json.loads(content)) == (408, {"error": "too_slow"})
    signature = sign_call(SECRETS, method, path, str(NOW), body_hash(body))
    name = path.rsplit("/", 1)[1] if method == "PUT" else "-"
    assert head["x-signature"] == answer_headers(SECRETS, SignedCall(signature, body_hash(body)), name, 408, content, NOW)["X-Signature"]
    assert max(held) > 0
    assert store.counts() == (0, 0, 0)


@pytest.mark.parametrize("door", [0, 1], ids=["sound", "task"])
@pytest.mark.parametrize(("later", "is_taken"), [(VALID_SECONDS, True), (VALID_SECONDS + 1, False)])
def test_the_signature_is_still_good_when_the_last_byte_is_here(door: int, later: int, is_taken: bool) -> None:
    store = Store(Later())
    slow = SlowCall(store)
    method, path, body = doors(uuid.uuid4())[door]
    steps = 0

    async def receive() -> Message:
        nonlocal steps
        steps += 1
        slow.now = float(NOW + (later if steps == 2 else 0))
        half = len(body) // 2
        return {"type": "http.request", "body": body[:half] if steps == 1 else body[half:], "more_body": steps == 1}

    status, _, content = slow.send(method, path, body, receive)
    if is_taken:
        assert status in (200, 202, 204)
    else:
        assert (status, json.loads(content)) == (408, {"error": "too_slow"})
        assert store.counts() == (0, 0, 0)


def test_deleted_again_it_is_remembered_from_then_on() -> None:
    later = Later()
    store = Store(later)
    name = uuid.uuid4()
    store.forget(name)
    later.move(KEEP_GONE_SECONDS - 1)
    store.forget(name)
    later.move(KEEP_GONE_SECONDS - 1)
    with pytest.raises(Gone):
        store.find(name, "hash")
    later.move(1)
    assert store.find(name, "hash") is None


def test_a_call_from_before_the_start_is_not_taken() -> None:
    """A restart forgets which ids were deleted, so it does not listen to anything that was signed before it."""
    now = [float(NOW)]
    app = Service(SECRETS, {practice.KEY: practice.adapter()}, Store(), 0, lambda: now[0], NOW)
    with service(practice.adapter(), started=app) as caller:
        # The one before may have taken a call that was signed a little ahead, so that much more is refused. /health answers at once.
        for seconds, signed_at, status in ((0, NOW, 401), (0, NOW + LEAD_SECONDS, 401), (30, NOW - 1, 401), (30, NOW + LEAD_SECONDS, 401)):
            now[0] = NOW + seconds
            assert caller.send("GET", f"/v1/jobs/{uuid.uuid4()}", timestamp=str(signed_at)).status_code == status
        assert caller.client.get("/health").status_code == 200
        now[0] = NOW + LEAD_SECONDS + 1
        assert caller.send("GET", f"/v1/jobs/{uuid.uuid4()}", timestamp=str(NOW + LEAD_SECONDS + 1)).status_code == 404


def test_the_sound_of_a_task_that_has_begun_is_not_kept_again() -> None:
    store = Store(Later())
    with service(moody.adapter(), wait_seconds=0.01, store=store) as caller:
        wish = job("voice_note_summary", VOICE, prompt_version="voice-1+silent", limit_seconds=30)
        put(caller, wish["id"])
        caller.post(wish)
        before = store.counts()
        assert put(caller, wish["id"]) == 204
        assert store.counts() == before
        done = job("voice_note_summary", VOICE)
        caller.ask(done, SOUND)
        assert put(caller, done["id"]) == 204
        assert store.counts() == (0, 2, before[2])


def test_an_honest_second_try_of_our_server_goes_on_working() -> None:
    """It lost the answer on the way and sends the sound and the task again: the same answer, and no second work."""
    with service(practice.adapter()) as caller:
        wish = job("voice_note_summary", VOICE)
        assert caller.ask(wish, SOUND) == caller.ask(wish, SOUND)
