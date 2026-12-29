"""What an AI must be able to do for us (spec/07 section 3). One class for each AI, the same tests for all (tests/contract)."""

from dataclasses import dataclass, field
from typing import Protocol

from app.contract import FailureCode, Inputs, Kind, Language, Speaker, Usage


class AdapterError(Exception):
    """Carries a code and never a word of a patient."""

    def __init__(self, code: FailureCode) -> None:
        super().__init__(code)
        self.code: FailureCode = code


@dataclass(frozen=True)
class Task:
    kind: Kind
    prompt_version: str
    language: Language
    case: str
    inputs: Inputs


@dataclass(frozen=True)
class HeardLine:
    start_ms: int
    end_ms: int
    text: str
    language: Language
    confidence_bp: int


@dataclass(frozen=True)
class Heard:
    lines: list[HeardLine]
    usage: Usage


@dataclass(frozen=True)
class Written:
    """The JSON as the model wrote it. It is not trusted: the runner holds it against the form of the kind."""

    json: str
    usage: Usage


class SpeechToText(Protocol):
    async def hear(self, task: Task, sound: bytes, speaker: Speaker) -> Heard: ...


class LanguageModel(Protocol):
    async def write(self, task: Task, heard: list[HeardLine], schema: dict[str, object]) -> Written: ...


class Ocr(Protocol):
    async def read_picture(self, task: Task, picture: bytes) -> Written: ...


@dataclass(frozen=True)
class Adapter:
    key: str
    stt: SpeechToText | None = None
    llm: LanguageModel | None = None
    ocr: Ocr | None = None
    offers: list[str] = field(init=False)

    def __post_init__(self) -> None:
        parts = {"stt_batch": self.stt, "llm": self.llm, "ocr": self.ocr}
        object.__setattr__(self, "offers", [name for name, part in parts.items() if part is not None])
