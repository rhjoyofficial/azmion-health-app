"""The tasks and sounds of the moment, in memory only. A restart forgets them, and our server then sends the task again.

Three promises (tests/test_memory.py):
- What lies here ends by itself, by a timer of its own, also when nobody calls any more.
- One account holds every byte that came in: from the first piece of an upload until its task has ended, however that comes about.
- A task that was deleted stays deleted, also when an old call is sent again.
"""

import asyncio
import uuid
from collections.abc import Awaitable, Callable
from dataclasses import dataclass
from typing import Protocol

from app.contract import JobAnswer
from app.signature import BODY_SECONDS, LEAD_SECONDS, VALID_SECONDS

MOST_OPEN = 32
MOST_KEPT = 512
MOST_SOUND_BYTES = 96 * 1_048_576
# Room beside the sounds for the tasks themselves: a house full of sounds must still take the tasks that use them up.
MOST_BYTES = MOST_SOUND_BYTES + 32 * 1_048_576
KEEP_SOUND_SECONDS = 120.0
KEEP_ANSWER_SECONDS = 600.0
# Longer than any old call can matter: signed a little ahead, sent at the last second, its body as slow as it may be, and some to spare.
KEEP_GONE_SECONDS = LEAD_SECONDS + VALID_SECONDS + BODY_SECONDS + 35


class Busy(Exception):  # noqa: N818
    pass


class OtherContent(Exception):  # noqa: N818
    """The same id with something else in it."""


class Gone(Exception):  # noqa: N818
    """This id was deleted a moment ago."""


class Timer(Protocol):
    def cancel(self) -> None: ...


type Later = Callable[[float, Callable[[], object]], Timer]


def on_the_loop(seconds: float, do: Callable[[], object]) -> Timer:
    return asyncio.get_running_loop().call_later(seconds, do)


class Room:
    """The bytes of one upload in the account. Whoever holds them last gives them back; a second time does nothing."""

    def __init__(self, store: Store, ceiling: int) -> None:
        self._store = store
        self._ceiling = ceiling
        self._size = 0

    def grow(self, size: int) -> None:
        if self._store.held + size > self._ceiling:
            raise Busy
        self._store.held += size
        self._size += size

    def give_back(self) -> None:
        self._store.held -= self._size
        self._size = 0


@dataclass
class _Sound:
    data: bytes
    content_hash: str
    room: Room
    end: Timer


@dataclass(eq=False)
class _Job:
    content_hash: str
    work: asyncio.Task[JobAnswer]
    end: Timer | None = None


class Store:
    def __init__(
        self,
        later: Later = on_the_loop,
        *,
        keep_sound_seconds: float = KEEP_SOUND_SECONDS,
        keep_answer_seconds: float = KEEP_ANSWER_SECONDS,
    ) -> None:
        self._later = later
        self._keep_sound_seconds = keep_sound_seconds
        self._keep_answer_seconds = keep_answer_seconds
        self._sounds: dict[uuid.UUID, _Sound] = {}
        self._jobs: dict[uuid.UUID, _Job] = {}
        self._gone: dict[uuid.UUID, Timer] = {}
        self.held = 0

    def counts(self) -> tuple[int, int, int]:
        """Sounds that wait, tasks that run or were not fetched yet, bytes in the account."""
        return len(self._sounds), len(self._jobs), self.held

    def reserve(self, ceiling: int) -> Room:
        return Room(self, ceiling)

    def put_sound(self, job: uuid.UUID, data: bytes, content_hash: str, room: Room) -> None:
        """Takes the room over. Where nothing is kept, it is given back here or by the caller who sees the refusal."""
        if job in self._gone:
            raise Gone
        known = self._sounds.get(job)
        if known is not None and known.content_hash != content_hash:
            raise OtherContent
        if known is not None or job in self._jobs:
            # Here already, or used up already by its task: our server only did not hear our answer.
            room.give_back()
            return
        end = self._later(self._keep_sound_seconds, lambda: self._drop_sound(job))
        self._sounds[job] = _Sound(data, content_hash, room, end)

    def has_sound(self, job: uuid.UUID) -> bool:
        return job in self._sounds

    def find(self, job: uuid.UUID, content_hash: str | None = None) -> asyncio.Task[JobAnswer] | None:
        """With the hash it is a task that wants to begin, without it only a question."""
        if content_hash is not None and job in self._gone:
            raise Gone
        found = self._jobs.get(job)
        if found is not None and content_hash is not None and found.content_hash != content_hash:
            raise OtherContent
        return None if found is None else found.work

    def is_full(self) -> bool:
        return len(self._jobs) >= MOST_KEPT or sum(not one.work.done() for one in self._jobs.values()) >= MOST_OPEN

    def start(
        self, job: uuid.UUID, content_hash: str, work: Callable[[bytes | None], Awaitable[JobAnswer]], room: Room
    ) -> asyncio.Task[JobAnswer]:
        """The sound that waits for this task and the room of both belong to the task from now on, and end with it."""
        sound = self._sounds.pop(job, None)
        if sound is not None:
            sound.end.cancel()

        async def run() -> JobAnswer:
            return await work(None if sound is None else sound.data)

        entry = _Job(content_hash, asyncio.create_task(run()))
        self._jobs[job] = entry
        rooms = [room] if sound is None else [room, sound.room]

        def ended(_: asyncio.Task[JobAnswer]) -> None:
            # Called once however it ended: done, failed or cancelled, even before its first step.
            for one in rooms:
                one.give_back()
            if self._jobs.get(job) is entry:
                entry.end = self._later(self._keep_answer_seconds, lambda: self._drop_job(job))

        entry.work.add_done_callback(ended)
        return entry.work

    def forget(self, job: uuid.UUID) -> None:
        self._drop_sound(job)
        found = self._drop_job(job)
        if found is not None:
            found.work.cancel()
        known = self._gone.pop(job, None)
        if known is not None:
            known.cancel()
        self._gone[job] = self._later(KEEP_GONE_SECONDS, lambda: self._drop_gone(job))

    def _drop_sound(self, job: uuid.UUID) -> None:
        sound = self._sounds.pop(job, None)
        if sound is not None:
            sound.end.cancel()
            sound.room.give_back()

    def _drop_job(self, job: uuid.UUID) -> _Job | None:
        found = self._jobs.pop(job, None)
        if found is not None and found.end is not None:
            found.end.cancel()
        return found

    def _drop_gone(self, job: uuid.UUID) -> None:
        self._gone.pop(job, None)
