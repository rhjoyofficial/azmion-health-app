"""The practice AI in a bad mood. It lives in the test image only (Dockerfile, stage `test`): the image that runs does not hold this file.

The mood is asked for at the end of the prompt version, "brief-1+slow", so the contract needs no word for it.
"""

import asyncio
import dataclasses

from starlette.types import ASGIApp

from app.adapters import practice
from app.adapters.contracts import Adapter, Heard, HeardLine, Task, Written
from app.contract import Speaker
from app.main import from_surroundings

SLOW_SECONDS = 12.0
WORDS_OF_A_PATIENT = "Rahima says her chest hurts"


class MoodySpeech:
    async def hear(self, task: Task, sound: bytes, speaker: Speaker) -> Heard:
        heard = await practice.PracticeSpeech().hear(task, sound, speaker)
        return dataclasses.replace(heard, lines=[]) if task.prompt_version.endswith("+deaf") else heard


class MoodyWriter:
    def __init__(self, slow_seconds: float = SLOW_SECONDS) -> None:
        self._slow_seconds = slow_seconds

    async def write(self, task: Task, heard: list[HeardLine], schema: dict[str, object]) -> Written:
        written = await practice.PracticeWriter().write(task, heard, schema)
        match task.prompt_version.partition("+")[2]:
            case "slow":
                await asyncio.sleep(self._slow_seconds)
            case "silent":
                await asyncio.Event().wait()
            case "half":
                return dataclasses.replace(written, json=written.json[: len(written.json) // 2])
            case "wrong":
                return dataclasses.replace(written, json='{"diagnosis": "something nobody asked for"}')
            case "broken":
                raise RuntimeError(WORDS_OF_A_PATIENT)
        return written


def adapter(slow_seconds: float = SLOW_SECONDS) -> Adapter:
    return Adapter(practice.KEY, stt=MoodySpeech(), llm=MoodyWriter(slow_seconds))


def application() -> ASGIApp:
    return from_surroundings({practice.KEY: adapter()})
