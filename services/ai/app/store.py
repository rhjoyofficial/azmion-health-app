"""The tasks and sounds of the moment, in memory only. A restart forgets them, and our server then sends the task again."""

import asyncio
import time
import uuid
from collections.abc import Awaitable, Callable
from dataclasses import dataclass

from app.contract import JobAnswer

MOST_OPEN = 32
MOST_KEPT = 512
MOST_SOUND_BYTES = 96 * 1_048_576
KEEP_ANSWER_SECONDS = 600
KEEP_SOUND_SECONDS = 120


class Busy(Exception):  # noqa: N818
    pass


class OtherContent(Exception):  # noqa: N818
    """The same id with something else in it."""


@dataclass
class _Sound:
    data: bytes
    content_hash: str
    came: float


@dataclass
class _Job:
    content_hash: str
    work: asyncio.Task[JobAnswer]
    began: float


class Store:
    def __init__(self, clock: Callable[[], float] = time.monotonic) -> None:
        self._clock = clock
        self._sounds: dict[uuid.UUID, _Sound] = {}
        self._jobs: dict[uuid.UUID, _Job] = {}

    def put_sound(self, job: uuid.UUID, data: bytes, content_hash: str) -> None:
        self._sweep()
        known = self._sounds.get(job)
        if known is not None:
            if known.content_hash != content_hash:
                raise OtherContent
            known.came = self._clock()
            return
        if sum(len(one.data) for one in self._sounds.values()) + len(data) > MOST_SOUND_BYTES:
            raise Busy
        self._sounds[job] = _Sound(data, content_hash, self._clock())

    def has_sound(self, job: uuid.UUID) -> bool:
        self._sweep()
        return job in self._sounds

    def take_sound(self, job: uuid.UUID) -> bytes | None:
        """It belongs to the task from now on and is gone with it."""
        sound = self._sounds.pop(job, None)
        return None if sound is None else sound.data

    def find(self, job: uuid.UUID, content_hash: str | None = None) -> asyncio.Task[JobAnswer] | None:
        self._sweep()
        found = self._jobs.get(job)
        if found is not None and content_hash is not None and found.content_hash != content_hash:
            raise OtherContent
        return None if found is None else found.work

    def is_full(self) -> bool:
        return len(self._jobs) >= MOST_KEPT or sum(not one.work.done() for one in self._jobs.values()) >= MOST_OPEN

    def start(self, job: uuid.UUID, content_hash: str, work: Callable[[], Awaitable[JobAnswer]]) -> asyncio.Task[JobAnswer]:
        async def _do() -> JobAnswer:
            return await work()

        task = asyncio.create_task(_do())
        self._jobs[job] = _Job(content_hash, task, self._clock())
        return task

    def forget(self, job: uuid.UUID) -> None:
        self._sounds.pop(job, None)
        found = self._jobs.pop(job, None)
        if found is not None:
            found.work.cancel()

    def _sweep(self) -> None:
        now = self._clock()
        for job in [key for key, one in self._sounds.items() if now - one.came > KEEP_SOUND_SECONDS]:
            del self._sounds[job]
        for job in [key for key, one in self._jobs.items() if one.work.done() and now - one.began > KEEP_ANSWER_SECONDS]:
            del self._jobs[job]
