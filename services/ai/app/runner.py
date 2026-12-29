"""Does one task: hear, write, look at the answer. Whatever goes wrong becomes one of our codes."""

import asyncio
import json
import time
from collections.abc import Callable

from pydantic import ValidationError

from app.adapters.contracts import Adapter, AdapterError, Heard, Task
from app.contract import (
    RESULT_OF,
    SECTIONS_OF,
    DraftResult,
    FailureCode,
    Form,
    JobAnswer,
    JobRequest,
    Segment,
    TrackInputs,
    TrackResult,
    Usage,
)

type Say = Callable[[str, str, str, str | None, int], None]


class Spent:
    """What the task cost so far. It is told also when the task fails: a company sends its bill for that too."""

    def __init__(self) -> None:
        self._began = time.monotonic()
        self._parts: list[Usage] = []

    def add(self, usage: Usage) -> None:
        self._parts.append(usage)

    def total(self) -> Usage:
        return Usage(
            model=self._parts[-1].model if self._parts else "",
            input_tokens=sum(part.input_tokens for part in self._parts),
            output_tokens=sum(part.output_tokens for part in self._parts),
            audio_seconds=sum(part.audio_seconds for part in self._parts),
            cost_usd_micros=sum(part.cost_usd_micros for part in self._parts),
            latency_ms=round((time.monotonic() - self._began) * 1000),
        )


async def run(request: JobRequest, task: Task, adapter: Adapter, sound: bytes | None, say: Say) -> JobAnswer:
    spent = Spent()
    error: FailureCode
    try:
        async with asyncio.timeout(request.limit_seconds):
            result = await _work(task, adapter, sound, spent)
    except TimeoutError:
        error = "timeout"
    except AdapterError as problem:
        error = problem.code
    except Exception:  # noqa: BLE001 the text of a strange error may hold a sentence of the patient: nobody keeps or logs it
        error = "adapter_failed"
    else:
        answer = JobAnswer(id=request.id, status="done", result=result.model_dump(), usage=spent.total())
        say(str(request.id), request.kind, "done", None, spent.total().latency_ms)
        return answer
    say(str(request.id), request.kind, "failed", error, spent.total().latency_ms)
    return JobAnswer(id=request.id, status="failed", error=error, usage=spent.total())


async def _work(task: Task, adapter: Adapter, sound: bytes | None, spent: Spent) -> Form:
    heard = Heard([], Usage(model=""))
    if sound is not None:
        if adapter.stt is None:
            raise AdapterError("not_offered")
        speaker = task.inputs.speaker if isinstance(task.inputs, TrackInputs) else "patient"
        heard = await adapter.stt.hear(task, sound, speaker)
        spent.add(heard.usage)
    if isinstance(task.inputs, TrackInputs):
        return _track(heard)
    if sound is not None and not heard.lines:
        raise AdapterError("bad_sound")
    if adapter.llm is None:
        raise AdapterError("not_offered")
    written = await adapter.llm.write(task, heard.lines, RESULT_OF[task.kind].model_json_schema())
    spent.add(written.usage)
    return _read(task, written.json)


def _track(heard: Heard) -> Form:
    try:
        return TrackResult(
            segments=[
                Segment(start_ms=one.start_ms, end_ms=one.end_ms, text=one.text, language=one.language, confidence_bp=one.confidence_bp)
                for one in heard.lines
            ]
        )
    except ValidationError as problem:
        raise AdapterError("bad_answer") from problem


def _read(task: Task, text: str) -> Form:
    """Our form or nothing: half a JSON, an unknown field and a medicine inside a note are all the same failure."""
    try:
        result = RESULT_OF[task.kind].model_validate_json(text)
    except (ValidationError, json.JSONDecodeError) as problem:
        raise AdapterError("bad_answer") from problem
    if isinstance(result, DraftResult) and any(
        item.section not in SECTIONS_OF[task.kind] or (item.medicine is not None) != (item.section == "rx_item") for item in result.items
    ):
        raise AdapterError("bad_answer")
    return result
