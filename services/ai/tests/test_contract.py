"""openapi.yaml and the code are one contract."""

from typing import Any

import pytest

from app import contract as forms
from app.adapters import practice
from app.main import STATUS_OF
from tests.support import contract, fits, service

SCHEMA_OF = {
    "voice_note_summary": ("VoiceNoteInputs", "VoiceNoteResult"),
    "pre_visit_brief": ("BriefInputs", "BriefResult"),
    "transcribe_track": ("TrackInputs", "TrackResult"),
    "soap_draft": ("DraftInputs", "DraftResult"),
    "rx_draft": ("DraftInputs", "DraftResult"),
    "care_plan_draft": ("DraftInputs", "DraftResult"),
    "triage": ("TriageInputs", "TriageResult"),
    "patient_chat_answer": ("TopicInputs", "TopicResult"),
    "evaluation": ("EvaluationInputs", "EvaluationResult"),
}


def resolved(part: Any, defs: dict[str, Any]) -> Any:
    """The bones of a form: names, needs, limits and lists of words, without titles, order and the way a "null" is written."""
    if isinstance(part, list):
        return [resolved(one, defs) for one in part]
    if not isinstance(part, dict):
        return part
    if "$ref" in part:
        return resolved(defs[part["$ref"].rpartition("/")[2]], defs)
    if set(part) >= {"allOf"} and len(part["allOf"]) == 1:
        return resolved({**part["allOf"][0], **{key: value for key, value in part.items() if key != "allOf"}}, defs)
    if "anyOf" in part and {"type": "null"} in part["anyOf"]:
        real = [one for one in part["anyOf"] if one != {"type": "null"}]
        return resolved({**real[0], "nullable": True}, defs)
    bones = {
        key: resolved(value, defs) if key != "properties" else {name: resolved(one, defs) for name, one in value.items()}
        for key, value in part.items()
        if key not in {"title", "description", "default", "$defs"}
    }
    if "enum" in bones:
        bones = {"enum": sorted(str(one) for one in bones["enum"] if one is not None)} | (
            {"nullable": True} if part.get("nullable") else {}
        )
    if "const" in bones:
        bones = {"enum": [bones["const"]]}
    if "required" in bones:
        bones["required"] = sorted(bones["required"])
    return bones


def of_file(name: str) -> Any:
    schemas = contract()["components"]["schemas"]
    return resolved(schemas[name], schemas)


def of_code(form: type[forms.Form]) -> Any:
    schema = form.model_json_schema(mode="serialization")
    return resolved(schema, schema.get("$defs", {}))


@pytest.mark.parametrize("kind", SCHEMA_OF)
def test_each_kind_has_the_same_forms_in_the_file_and_in_the_code(kind: str) -> None:
    inputs, result = SCHEMA_OF[kind]
    assert of_code(forms.INPUTS_OF[kind]) == of_file(inputs)
    assert of_code(forms.RESULT_OF[kind]) == of_file(result)


def test_the_kinds_are_the_same() -> None:
    kinds = set(contract()["components"]["schemas"]["Kind"]["enum"])
    assert kinds == set(SCHEMA_OF) == set(forms.INPUTS_OF) == set(forms.RESULT_OF)


def test_the_words_of_a_refusal_are_the_same() -> None:
    assert set(contract()["components"]["schemas"]["Refusal"]["properties"]["error"]["enum"]) == set(STATUS_OF)


def test_the_doors_are_those_of_the_file_and_no_others() -> None:
    with service(practice.adapter()) as caller:
        health = caller.client.get("/health")
        assert health.status_code == 200
        fits("Health", health.json())
        for page in ("/docs", "/redoc", "/openapi.json", "/", "/v1", "/v1/jobs/", "/metrics"):
            assert caller.client.get(page).status_code in {404, 405}, page
    paths = {path: set(methods) - {"parameters"} for path, methods in contract()["paths"].items()}
    assert paths == {
        "/health": {"get"},
        "/v1/sounds/{job}": {"put"},
        "/v1/jobs": {"post"},
        "/v1/jobs/{job}": {"get", "delete"},
    }
