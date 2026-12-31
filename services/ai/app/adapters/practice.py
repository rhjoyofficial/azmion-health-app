"""The practice AI (plan-WP-20 decision 5): prepared answers, always the same ones. It asks no model and costs nothing.

It does not decide whether it may answer: our server does (MayAnswer), before a task is ever sent.
"""

import json
from functools import cache
from pathlib import Path
from typing import Literal

from pydantic import Field

from app.adapters.contracts import Adapter, Heard, HeardLine, Task, Written
from app.contract import (
    SECTIONS_OF,
    BriefInputs,
    DraftInputs,
    DraftItem,
    EvaluationInputs,
    Form,
    Language,
    Medicine,
    Source,
    Speaker,
    TopicInputs,
    TrackInputs,
    TriageInputs,
    Usage,
    VoiceNoteInputs,
)

KEY = "fake"
MODEL = "practice-1"
FOLDER = Path(__file__).resolve().parents[2] / "practice"
# One piece of sound is five minutes long (plan-WP-20 decision 2).
PIECE_MS = 300_000

type NotHeard = Literal["allergies", "medicines_now", "pregnancy", "follow_up"]


class Words(Form):
    bn: str = Field(min_length=1)
    en: str = Field(min_length=1)

    def of(self, language: Language) -> str:
        return self.bn if language == "bn" else self.en


class ScriptLine(Form):
    speaker: Speaker
    start_ms: int
    end_ms: int
    text: str
    confidence_bp: int


class ScriptSummary(Form):
    text: Words
    line: int


class ScriptVoice(Form):
    lines: list[ScriptLine]
    summary: list[ScriptSummary] = Field(min_length=1, max_length=3)


class ScriptItem(Form):
    section: Literal["subjective", "objective", "assessment", "plan", "rx_item", "test", "advice", "follow_up"]
    text: Words
    medicine: Medicine | None = None
    lines: list[int]
    confidence_bp: int


class Script(Form):
    id: str
    warning: Literal["practice, not medical advice"]
    title: str
    voice: ScriptVoice
    talk: list[ScriptLine]
    drafts: list[ScriptItem]
    not_heard: list[NotHeard]


@cache
def scripts() -> tuple[Script, ...]:
    found = tuple(Script.model_validate_json(path.read_text(encoding="utf-8")) for path in sorted(FOLDER.glob("*.json")))
    if not found:
        message = "no practice script"
        raise RuntimeError(message)
    return found


def script_for(case: str) -> Script:
    return scripts()[int(case, 16) % len(scripts())]


class PracticeSpeech:
    """Hears nothing: it answers with the lines of the script that fall into this piece of the talk."""

    async def hear(self, task: Task, sound: bytes, speaker: Speaker) -> Heard:
        del sound
        script = script_for(task.case)
        if isinstance(task.inputs, TrackInputs):
            begin = task.inputs.piece * PIECE_MS
            lines = [line for line in script.talk if line.speaker == speaker and begin <= line.start_ms < begin + PIECE_MS]
            seconds = task.inputs.seconds
        else:
            begin = 0
            lines = script.voice.lines
            seconds = task.inputs.seconds if isinstance(task.inputs, VoiceNoteInputs) else 0
        heard = [HeardLine(line.start_ms - begin, line.end_ms - begin, line.text, "bn", line.confidence_bp) for line in lines]
        return Heard(heard, Usage(model=MODEL, audio_seconds=seconds))


BRIEF_SECTION: dict[str, str] = {
    "medicine": "medicines",
    "allergy": "allergies",
    "condition": "past",
    "record": "past",
    "voice_note": "complaint",
}
SHOWN = 160
BRIEF_LINES = 8


class PracticeWriter:
    async def write(self, task: Task, heard: list[HeardLine], schema: dict[str, object]) -> Written:
        del schema  # it knows its forms by heart
        answer = self._answer(task, heard)
        text = json.dumps(answer, ensure_ascii=False)
        # Made-up but steady numbers, so that the cost page has something to add up. The practice AI costs nothing.
        return Written(text, Usage(model=MODEL, input_tokens=len(task.inputs.model_dump_json()) // 4, output_tokens=len(text) // 4))

    def _answer(self, task: Task, heard: list[HeardLine]) -> dict[str, object]:
        inputs = task.inputs
        if isinstance(inputs, BriefInputs):
            return {"lines": [_brief_line(source, place, task.language) for place, source in enumerate(_for_brief(inputs.sources))]}
        if isinstance(inputs, DraftInputs):
            return _draft(task, inputs)
        if isinstance(inputs, TriageInputs):
            return {"level": _level(inputs)}
        if isinstance(inputs, TopicInputs):
            return _topic(inputs)
        if isinstance(inputs, EvaluationInputs):
            return {"text": f"practice answer: {inputs.sentence}"}
        script = script_for(task.case)
        return {
            "summary": [
                {
                    "text": line.text.of(task.language),
                    "start_ms": heard[line.line - 1].start_ms,
                    "confidence_bp": heard[line.line - 1].confidence_bp,
                }
                for line in script.voice.summary
                if line.line <= len(heard)
            ]
        }


def _for_brief(sources: list[Source]) -> list[Source]:
    """What was written stands before the questions left open. More than eight: the first ones, the form itself holds the rest."""
    return sorted(sources, key=lambda source: source.text.strip() == "")[:BRIEF_LINES]


def _brief_line(source: Source, place: int, language: Language) -> dict[str, object]:
    """Only repeats what is there, so each line really stands on its source. It adds nothing."""
    text = " ".join(source.text.split())
    if text == "":
        unanswered = "উত্তর দেওয়া হয়নি" if language == "bn" else "not answered"
        return {
            "section": "not_answered",
            "text": f"{source.label[:SHOWN]}: {unanswered}",
            "source_refs": [source.ref],
            "confidence_bp": 9900,
        }
    section = BRIEF_SECTION.get(source.type, "complaint" if place == 0 else "other")
    short = text if len(text) <= SHOWN else f"{text[: SHOWN - 3].rstrip()}..."
    return {"section": section, "text": f"{source.label[:SHOWN]}: {short}", "source_refs": [source.ref], "confidence_bp": 9000}


def _draft(task: Task, inputs: DraftInputs) -> dict[str, object]:
    """The script knows its lines by their words: a line that is not in the talk we were given is no source."""
    script = script_for(task.case)
    number_of = {line.text: line.n for line in inputs.lines}
    items = [
        DraftItem(
            section=item.section,
            text=item.text.of(task.language),
            medicine=item.medicine,
            source_lines=[number_of[text] for text in (script.talk[n - 1].text for n in item.lines) if text in number_of],
            confidence_bp=item.confidence_bp,
        ).model_dump()
        for item in script.drafts
        if item.section in SECTIONS_OF[task.kind]
    ]
    return {"items": items, "not_heard": list(script.not_heard)}


# A few words, so that every way of the page can be tried. This sorts nobody in earnest.
BEYOND = ("my child", "my baby", "pregnan", " days", " weeks", "since ", "দিন ধরে", "আমার বাচ্চা", "গর্ভ", "din dhore")
DANGER = "practice danger"
EASY = "easy words"
WRONG = "practice wrong words"


def _level(inputs: TriageInputs) -> str:
    text = f" {inputs.lines[-1].text.lower()} "
    if DANGER in text:
        return "danger"
    return "beyond_normal" if any(word in text for word in BEYOND) else "normal"


def _topic(inputs: TopicInputs) -> dict[str, object]:
    """The first topic one of whose phrases stands in the question, and the kind of doctor that is named in it."""
    text = inputs.lines[-1].text.lower()
    topic = next((one for one in inputs.topics if any(phrase.lower() in text for phrase in one.phrases)), None)
    doctor = next((one.code for one in inputs.specialities if one.name.lower() in text), None)
    return {"topic": topic.code if topic else None, "speciality": doctor, "text": _reworded(topic.text, text) if topic else None}


def _reworded(approved: str, asked: str) -> str | None:
    """Only when it is asked to, so that both ways can be tried: words that pass the check of the caller, and words that must not."""
    if not approved:
        return None
    if WRONG in asked:
        return f"Take two tablets. {approved}"
    return f"In short: {approved}" if EASY in asked else None


def adapter() -> Adapter:
    return Adapter(KEY, stt=PracticeSpeech(), llm=PracticeWriter())
