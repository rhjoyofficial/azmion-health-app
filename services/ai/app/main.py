"""The doors of the service: openapi.yaml, and nothing else. No page, no document, no way to ask for more."""

import asyncio
import json
import os
import sys
import time
import uuid
from collections.abc import Callable
from dataclasses import dataclass, field

from fastapi import FastAPI, Request, Response
from pydantic import ValidationError
from starlette.types import ASGIApp, Message, Receive, Scope, Send

from app.adapters import practice
from app.adapters.contracts import Adapter, Task
from app.contract import INPUTS_OF, NEEDS_SOUND, JobAnswer, JobRequest, RefusalCode
from app.runner import run
from app.signature import BODY_SECONDS, LEAD_SECONDS, Secrets, SignedCall, answer_headers, body_hash, check_call, is_fresh
from app.sounds import MAX_BYTES as SOUND_BYTES
from app.sounds import is_sound
from app.store import MOST_BYTES, MOST_SOUND_BYTES, Busy, Gone, OtherContent, Room, Store

TASK_BYTES = 2 * 1_048_576
WAIT_SECONDS = 10.0
NOBODY = "-"

STATUS_OF: dict[RefusalCode, int] = {
    "bad_signature": 401,
    "unknown_job": 404,
    "other_content": 409,
    "too_slow": 408,
    "no_sound": 409,
    "forgotten": 410,
    "too_big": 413,
    "bad_request": 422,
    "not_a_sound": 422,
    "unknown_adapter": 422,
    "busy": 503,
}


class Refused(Exception):  # noqa: N818
    def __init__(self, code: RefusalCode) -> None:
        super().__init__(code)
        self.code: RefusalCode = code


@dataclass(frozen=True)
class Service:
    secrets: Secrets
    adapters: dict[str, Adapter]
    store: Store
    wait_seconds: float = WAIT_SECONDS
    clock: Callable[[], float] = time.time
    # A restart forgets which tasks were deleted, so no call that the one before may have taken is listened to: also not one that was
    # signed a little ahead. For the first seconds that is every call; our server then signs anew and tries again.
    began: int = field(default_factory=lambda: int(time.time()))
    body_seconds: float = BODY_SECONDS


def say(job: str, kind: str, status: str, error: str | None, ms: int) -> None:
    """The whole log: ids, codes and times, never a word of a task or an answer."""
    sys.stdout.write(json.dumps({"job": job, "kind": kind, "status": status, "error": error, "ms": ms}) + "\n")
    sys.stdout.flush()


class Quiet:
    """The server would write the whole text of a strange error into the log. Here it leaves only its name."""

    def __init__(self, app: ASGIApp) -> None:
        self._app = app

    async def __call__(self, scope: Scope, receive: Receive, send: Send) -> None:
        has_begun = False

        async def sent(message: Message) -> None:
            nonlocal has_begun
            has_begun = True
            await send(message)

        try:
            await self._app(scope, receive, sent)
        except Exception as problem:  # noqa: BLE001
            say(NOBODY, NOBODY, "broken", type(problem).__name__, 0)
            if scope["type"] == "http" and not has_begun:
                await Response(status_code=500)(scope, receive, send)


def create_app(service: Service) -> ASGIApp:  # noqa: C901 the five doors stand together
    app = FastAPI(openapi_url=None, docs_url=None, redoc_url=None, redirect_slashes=False)

    def is_known(request: Request) -> SignedCall:
        call = check_call(service.secrets, request.method, request.url.path, request.headers, int(service.clock()))
        if call is None or request.url.query != "" or call.signed_at <= service.began + LEAD_SECONDS:
            raise Refused("bad_signature")
        return call

    def signed(call: SignedCall, job: str, status: int, content: bytes = b"") -> Response:
        headers = answer_headers(service.secrets, call, job, status, content, int(service.clock()))
        return Response(content, status, headers, media_type="application/json" if content else None)

    def refusal(call: SignedCall, job: str, code: RefusalCode) -> Response:
        return signed(call, job, STATUS_OF[code], json.dumps({"error": code}).encode())

    async def read(request: Request, call: SignedCall, most: int, room: Room) -> bytes:
        """Counted while it comes in: a wrong length in the head deceives nobody, and what is half here is in the account too.

        One time limit for all of it, and the signature must still be good at the end. Else somebody with an old head could let its body
        drip until the deleted id is forgotten. After this nothing waits any more before the store is asked.
        """
        parts: list[bytes] = []
        size = 0
        try:
            async with asyncio.timeout(service.body_seconds):
                async for part in request.stream():
                    size += len(part)
                    if size > most:
                        raise Refused("too_big")
                    room.grow(len(part))
                    parts.append(part)
        except TimeoutError:
            raise Refused("too_slow") from None
        if not is_fresh(call.signed_at, int(service.clock())):
            raise Refused("too_slow")
        body = b"".join(parts)
        if body_hash(body) != call.body_hash:
            raise Refused("bad_signature")
        return body

    async def told(call: SignedCall, job: uuid.UUID, work: asyncio.Task[JobAnswer], wait: float) -> Response:
        await asyncio.wait({work}, timeout=wait)
        if work.cancelled():
            return refusal(call, str(job), "unknown_job")
        answer = work.result() if work.done() else JobAnswer(id=job, status="running")
        return signed(call, str(job), 200 if work.done() else 202, answer.model_dump_json().encode())

    @app.exception_handler(Refused)
    async def not_known(_: Request, problem: Refused) -> Response:
        """Without a signature there is nothing to bind an answer to: this one is not signed."""
        return Response(json.dumps({"error": problem.code}), STATUS_OF[problem.code], media_type="application/json")

    @app.get("/health")
    async def health() -> dict[str, object]:
        return {"status": "ok", "adapters": {key: adapter.offers for key, adapter in service.adapters.items()}}

    @app.put("/v1/sounds/{name}")
    async def put_sound(name: str, request: Request) -> Response:
        call = is_known(request)
        room = service.store.reserve(MOST_SOUND_BYTES)
        is_kept = False
        try:
            data = await read(request, call, SOUND_BYTES, room)
            job = _uuid(name)
            if not is_sound(data):
                raise Refused("not_a_sound")
            service.store.put_sound(job, data, call.body_hash, room)
            is_kept = True
        except (Refused, *REFUSED_BY_STORE) as problem:
            return refusal(call, name, _code(problem))
        finally:
            # Also when the line breaks in the middle or the call is cancelled.
            if not is_kept:
                room.give_back()
        return signed(call, name, 204)

    @app.post("/v1/jobs")
    async def post_job(request: Request) -> Response:
        call = is_known(request)
        name = NOBODY
        room = service.store.reserve(MOST_BYTES)
        has_begun = False
        try:
            wish, task = _task(await read(request, call, TASK_BYTES, room))
            name = str(wish.id)
            work = service.store.find(wish.id, call.body_hash)
            if work is None:
                work = _start(service, wish, task, call.body_hash, room)
                has_begun = True
        except (Refused, *REFUSED_BY_STORE) as problem:
            return refusal(call, name, _code(problem))
        finally:
            if not has_begun:
                room.give_back()
        return await told(call, wish.id, work, service.wait_seconds)

    @app.get("/v1/jobs/{name}")
    async def get_job(name: str, request: Request) -> Response:
        call = is_known(request)
        try:
            job = _uuid(name)
        except Refused as problem:
            return refusal(call, name, problem.code)
        work = service.store.find(job)
        return refusal(call, name, "unknown_job") if work is None else await told(call, job, work, 0)

    @app.delete("/v1/jobs/{name}")
    async def delete_job(name: str, request: Request) -> Response:
        call = is_known(request)
        try:
            service.store.forget(_uuid(name))
        except Refused as problem:
            return refusal(call, name, problem.code)
        return signed(call, name, 204)

    return Quiet(app)


REFUSED_BY_STORE = (Busy, Gone, OtherContent)


def _code(problem: Exception) -> RefusalCode:
    match problem:
        case Refused():
            return problem.code
        case Gone():
            return "forgotten"
        case OtherContent():
            return "other_content"
        case _:
            return "busy"


def _uuid(name: str) -> uuid.UUID:
    try:
        job = uuid.UUID(name)
    except ValueError:
        raise Refused("unknown_job") from None
    if str(job) != name:
        raise Refused("unknown_job")
    return job


def _task(body: bytes) -> tuple[JobRequest, Task]:
    try:
        wish = JobRequest.model_validate_json(body)
        inputs = INPUTS_OF[wish.kind].model_validate(wish.inputs)
    except ValidationError:
        # Its text repeats what came in.
        raise Refused("bad_request") from None
    return wish, Task(wish.kind, wish.prompt_version, wish.language, wish.case, inputs)  # type: ignore[arg-type]


def _start(service: Service, wish: JobRequest, task: Task, content_hash: str, room: Room) -> asyncio.Task[JobAnswer]:
    adapter = service.adapters.get(wish.adapter)
    if adapter is None:
        raise Refused("unknown_adapter")
    if service.store.is_full():
        raise Refused("busy")
    needs_sound = wish.kind in NEEDS_SOUND
    if needs_sound and not service.store.has_sound(wish.id):
        raise Refused("no_sound")
    return service.store.start(wish.id, content_hash, lambda sound: run(wish, task, adapter, sound if needs_sound else None, say), room)


def from_surroundings(adapters: dict[str, Adapter]) -> ASGIApp:
    secrets = Secrets(os.environ.get("AI_REQUEST_SECRET", "").encode(), os.environ.get("AI_ANSWER_SECRET", "").encode())
    return create_app(Service(secrets, adapters, Store()))


def application() -> ASGIApp:
    """uvicorn --factory app.main:application"""
    practice.scripts()
    return from_surroundings({practice.KEY: practice.adapter()})
