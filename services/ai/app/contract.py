"""The forms of openapi.yaml as Python classes. tests/test_contract.py holds the two against each other."""

import uuid
from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field

type Kind = Literal[
    "voice_note_summary",
    "pre_visit_brief",
    "transcribe_track",
    "soap_draft",
    "rx_draft",
    "care_plan_draft",
    "triage",
    "patient_chat_answer",
    "evaluation",
]
type Language = Literal["bn", "en"]
type Speaker = Literal["doctor", "patient", "other"]
type FailureCode = Literal["bad_sound", "bad_answer", "adapter_failed", "timeout", "not_offered"]
type RefusalCode = Literal[
    "bad_signature",
    "bad_request",
    "too_big",
    "not_a_sound",
    "no_sound",
    "unknown_job",
    "forgotten",
    "too_slow",
    "other_content",
    "unknown_adapter",
    "busy",
]

type Count = Annotated[int, Field(ge=0)]
type Sure = Annotated[int, Field(ge=0, le=10_000)]
type SoundSeconds = Annotated[int, Field(ge=1, le=600)]


class Form(BaseModel):
    """No unknown field, no "5" for 5: what does not fit exactly is refused."""

    model_config = ConfigDict(extra="forbid", frozen=True, strict=True)


class Person(Form):
    age_band: Literal["under_1", "1_to_4", "5_to_11", "12_to_17", "18_to_39", "40_to_59", "60_and_over", "unknown"]
    sex: Literal["female", "male", "other", "unknown"]


class Source(Form):
    ref: Annotated[str, Field(pattern=r"^s[1-9][0-9]{0,2}$")]
    type: Literal["form_field", "voice_note", "record", "medicine", "allergy", "condition"]
    label: Annotated[str, Field(max_length=300)]
    text: Annotated[str, Field(max_length=4000)]


class VoiceNoteInputs(Form):
    person: Person
    seconds: SoundSeconds


class BriefInputs(Form):
    person: Person
    sources: Annotated[list[Source], Field(min_length=1, max_length=60)]


class TrackInputs(Form):
    speaker: Speaker
    piece: Annotated[int, Field(ge=0, le=999)]
    seconds: SoundSeconds


class TalkLine(Form):
    n: Annotated[int, Field(ge=1)]
    speaker: Speaker
    text: Annotated[str, Field(max_length=4000)]


class DraftInputs(Form):
    person: Person
    lines: Annotated[list[TalkLine], Field(min_length=1, max_length=3000)]
    sources: Annotated[list[Source], Field(max_length=60)]


class HelperLine(Form):
    n: Annotated[int, Field(ge=1)]
    by: Literal["person", "helper"]
    text: Annotated[str, Field(max_length=4000)]


type HelperLines = Annotated[list[HelperLine], Field(min_length=1, max_length=6)]


class TriageInputs(Form):
    person: Person
    lines: HelperLines


class Topic(Form):
    code: Annotated[str, Field(pattern=r"^[a-z0-9_]{1,60}$")]
    title: Annotated[str, Field(max_length=200)]
    phrases: Annotated[list[Annotated[str, Field(max_length=200)]], Field(max_length=100)]
    text: Annotated[str, Field(max_length=4000)] = ""


class DoctorKind(Form):
    code: Annotated[str, Field(max_length=100)]
    name: Annotated[str, Field(max_length=200)]


class TopicInputs(Form):
    person: Person
    lines: HelperLines
    topics: Annotated[list[Topic], Field(max_length=500)]
    specialities: Annotated[list[DoctorKind], Field(max_length=200)]


class EvaluationInputs(Form):
    sentence: Annotated[str, Field(min_length=1, max_length=200)]


type Inputs = VoiceNoteInputs | BriefInputs | TrackInputs | DraftInputs | TriageInputs | TopicInputs | EvaluationInputs

INPUTS_OF: dict[str, type[Form]] = {
    "voice_note_summary": VoiceNoteInputs,
    "pre_visit_brief": BriefInputs,
    "transcribe_track": TrackInputs,
    "soap_draft": DraftInputs,
    "rx_draft": DraftInputs,
    "care_plan_draft": DraftInputs,
    "triage": TriageInputs,
    "patient_chat_answer": TopicInputs,
    "evaluation": EvaluationInputs,
}


class JobRequest(Form):
    id: uuid.UUID
    kind: Kind
    adapter: Annotated[str, Field(pattern=r"^[a-z][a-z0-9_]{0,39}$")]
    prompt_version: Annotated[str, Field(pattern=r"^[a-z0-9][a-z0-9.+-]{0,39}$")]
    language: Language
    case: Annotated[str, Field(pattern=r"^[0-9a-f]{16}$")]
    limit_seconds: Annotated[int, Field(ge=1, le=600)]
    inputs: dict[str, object]


class SummaryLine(Form):
    text: Annotated[str, Field(min_length=1, max_length=500)]
    start_ms: Count
    confidence_bp: Sure


class VoiceNoteResult(Form):
    summary: Annotated[list[SummaryLine], Field(min_length=1, max_length=3)]


class BriefLine(Form):
    section: Literal["complaint", "since", "danger", "medicines", "allergies", "past", "other", "not_answered"]
    text: Annotated[str, Field(min_length=1, max_length=500)]
    source_refs: Annotated[list[Annotated[str, Field(max_length=10)]], Field(max_length=10)]
    confidence_bp: Sure


class BriefResult(Form):
    lines: Annotated[list[BriefLine], Field(min_length=1, max_length=8)]


class Segment(Form):
    start_ms: Count
    end_ms: Count
    text: Annotated[str, Field(min_length=1, max_length=4000)]
    language: Language
    confidence_bp: Sure


class TrackResult(Form):
    segments: Annotated[list[Segment], Field(max_length=2000)]


class Medicine(Form):
    heard_name: Annotated[str, Field(min_length=1, max_length=200)]
    strength: Annotated[str, Field(max_length=60)] | None
    dose: Annotated[str, Field(max_length=60)] | None
    times: Annotated[str, Field(max_length=60)] | None
    days: Annotated[int, Field(ge=1, le=365)] | None


class DraftItem(Form):
    section: Literal["subjective", "objective", "assessment", "plan", "rx_item", "test", "advice", "follow_up"]
    text: Annotated[str, Field(min_length=1, max_length=2000)]
    medicine: Medicine | None
    source_lines: Annotated[list[Annotated[int, Field(ge=1)]], Field(max_length=6)]
    confidence_bp: Sure


class DraftResult(Form):
    items: Annotated[list[DraftItem], Field(max_length=60)]
    not_heard: list[Literal["allergies", "medicines_now", "pregnancy", "follow_up"]]


class TriageResult(Form):
    level: Literal["normal", "beyond_normal", "danger"]


class TopicResult(Form):
    topic: Annotated[str, Field(max_length=60)] | None
    speciality: Annotated[str, Field(max_length=100)] | None
    # The text of the topic in simpler words. The program that asked holds it against the text and may throw it away.
    text: Annotated[str, Field(max_length=4000)] | None = None


class EvaluationResult(Form):
    text: Annotated[str, Field(min_length=1, max_length=500)]


RESULT_OF: dict[str, type[Form]] = {
    "voice_note_summary": VoiceNoteResult,
    "pre_visit_brief": BriefResult,
    "transcribe_track": TrackResult,
    "soap_draft": DraftResult,
    "rx_draft": DraftResult,
    "care_plan_draft": DraftResult,
    "triage": TriageResult,
    "patient_chat_answer": TopicResult,
    "evaluation": EvaluationResult,
}

# Which parts of a draft a task may fill: a note that writes a medicine is a wrong answer, not a longer one.
SECTIONS_OF: dict[str, frozenset[str]] = {
    "soap_draft": frozenset({"subjective", "objective", "assessment", "plan"}),
    "rx_draft": frozenset({"rx_item", "test"}),
    "care_plan_draft": frozenset({"advice", "follow_up"}),
}

NEEDS_SOUND = frozenset({"voice_note_summary", "transcribe_track"})


class Usage(Form):
    model: Annotated[str, Field(max_length=80)]
    input_tokens: Count = 0
    output_tokens: Count = 0
    audio_seconds: Count = 0
    cost_usd_micros: Count = 0
    latency_ms: Count = 0


class JobAnswer(Form):
    id: uuid.UUID
    status: Literal["running", "done", "failed"]
    error: FailureCode | None = None
    result: dict[str, object] | None = None
    usage: Usage | None = None
