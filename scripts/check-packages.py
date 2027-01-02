#!/usr/bin/env python3
"""Does a package we use have a known hole? Asks composer, pnpm and pip-audit about the locked versions (plan-WP-26 part 26a).

    python scripts/check-packages.py

Runs in every gate (scripts/check.ps1, .github/workflows/packages.yml) and once a week by itself. It installs nothing of ours and changes
nothing: composer and pip-audit work in a container of their own, pnpm reads the lock file. It needs Docker, pnpm and the net.

Red: a hole of weight high or critical, or of a weight nobody names. Less than that is said and is not red.
A hole that cannot be closed yet stands in scripts/audit/exceptions.json, each with these four:
    {"id": "GHSA-...", "package": "ws", "reason": "why it cannot hurt us until then", "until": "2027-02-01"}
It holds up to that day; the day after, the gate is red.
Exit code: 0 clean, 1 red, 2 a tool gave no answer (that is never "clean").
"""

import json
import shutil
import subprocess
import sys
import time
from dataclasses import dataclass
from datetime import date, datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SERVER = ROOT / "apps/server"
AI = ROOT / "services/ai"
AUDIT = ROOT / "scripts/audit"
EXCEPTIONS = AUDIT / "exceptions.json"

# The composer of infra/server/app/Dockerfile and the Python of services/ai/Dockerfile.
COMPOSER_IMAGE = "composer:2.10.3"
PYTHON_IMAGE = "python:3.14.11-slim@sha256:6d1ef73b35eb9aa9e2e268517bc82e2e8ec7a74dbac397b46c70b020331084d0"

NOT_RED = {"medium", "moderate", "low", "info"}
TRIES = 3


class NotAsked(Exception):
    """A tool gave no answer we can read."""


@dataclass(frozen=True)
class Notice:
    tool: str
    package: str
    ids: frozenset
    severity: str | None
    title: str
    link: str

    def line(self) -> str:
        return f"{self.package} ({self.tool}, {self.severity or 'weight not named'}): {self.title} [{', '.join(sorted(self.ids))}] {self.link}"


def read_composer(answer: dict) -> list[Notice]:
    if "advisories" not in answer:
        raise NotAsked("composer names no list of holes")
    # PHP writes an empty list as [] and a full one as an object.
    packages = answer["advisories"] or {}
    return [
        Notice("composer", package, known(one.get("advisoryId"), one.get("cve"), *(s.get("remoteId") for s in one.get("sources") or [])),
               one.get("severity"), one.get("title") or "", one.get("link") or "")
        for package, notices in packages.items()
        # When some of them were left out, composer writes the rest with their old numbers, as an object.
        for one in (notices.values() if isinstance(notices, dict) else notices)
    ]


def read_pnpm(answer: dict) -> list[Notice]:
    if not isinstance(answer.get("advisories"), dict):
        raise NotAsked(f"pnpm names no list of holes: {json.dumps(answer)[:300]}")
    return [
        Notice("pnpm", one["module_name"], known(one.get("github_advisory_id"), *(one.get("cves") or [])),
               one.get("severity"), one.get("title") or "", one.get("url") or "")
        for one in answer["advisories"].values()
    ]


def read_pip(answer: dict) -> list[Notice]:
    """pip-audit names no weight, so every hole it finds is red."""
    packages = answer.get("dependencies")
    if not packages:
        raise NotAsked("pip-audit looked at no package")
    left_out = [one["name"] for one in packages if "vulns" not in one]
    if left_out:
        raise NotAsked(f"pip-audit did not look at {', '.join(left_out)}")
    return [
        Notice("pip-audit", one["name"], known(hole["id"], *(hole.get("aliases") or [])), None,
               f"{one['version']}, closed in {', '.join(hole.get('fix_versions') or []) or 'no version yet'}", f"https://osv.dev/{hole['id']}")
        for one in packages for hole in one["vulns"]
    ]


def known(*ids: str | None) -> frozenset:
    return frozenset(one for one in ids if one)


def judge(notices: list[Notice], exceptions: list, today: date) -> tuple[list[str], list[str]]:
    """What is red, and what is only said."""
    red, said, holding = [], [], []
    for one in exceptions:
        fault = fault_of(one, today)
        if fault:
            red.append(f"exceptions.json, {json.dumps(one, ensure_ascii=False)}: {fault}")
        else:
            holding.append(one)

    used = []
    for notice in notices:
        exception = next((one for one in holding if one["package"] == notice.package and one["id"] in notice.ids), None)
        if exception:
            used.append(exception)
            said.append(f"exception up to {exception['until']}: {notice.line()} Reason: {exception['reason']}")
        elif (notice.severity or "").lower() in NOT_RED:
            said.append(f"not red: {notice.line()}")
        else:
            red.append(notice.line())
    said += [f"no longer needed, take it out of exceptions.json: {one['id']} ({one['package']})" for one in holding if one not in used]
    return red, said


def fault_of(exception: object, today: date) -> str | None:
    if not isinstance(exception, dict):
        return "it needs id, package, reason and until"
    for field in ("id", "package", "reason", "until"):
        if not isinstance(exception.get(field), str) or not exception[field].strip():
            return f"{field} is missing"
    try:
        until = date.fromisoformat(exception["until"])
    except ValueError:
        return "until is no date (2027-02-01)"
    return f"it ended on {until}" if until < today else None


def ask(command: list[str], folder: Path) -> dict:
    """The tools end with an error code when they find something, so the code says nothing: the answer must be json."""
    program = shutil.which(command[0])
    if program is None:
        raise NotAsked(f"{command[0]} is not on this machine")
    words = ""
    for number in range(1, TRIES + 1):
        try:
            done = subprocess.run([program, *command[1:]], cwd=folder, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=300)
            answer = json.loads(done.stdout)
            if isinstance(answer, dict) and "error" not in answer:
                return answer
            words = done.stdout
        except subprocess.TimeoutExpired:
            words = "no answer in 5 minutes"
        except ValueError:
            words = done.stderr or done.stdout
        if number < TRIES:
            time.sleep(10 * number)
    raise NotAsked(f"{command[0]} gave no answer: {words.strip()[-500:]}")


def in_container(image: str, files: dict[Path, str], *command: str) -> list[str]:
    mounts = [part for here, there in files.items() for part in ("-v", f"{here.as_posix()}:{there}:ro")]
    return ["docker", "run", "--rm", "--memory", "1g", *mounts, image, *command]


def composer() -> list[Notice]:
    files = {SERVER / name: f"/app/{name}" for name in ("composer.json", "composer.lock")}
    return read_composer(ask(in_container(COMPOSER_IMAGE, files, "composer", "audit", "--locked", "--format=json", "--no-interaction", "--no-plugins"), ROOT))


def pnpm() -> list[Notice]:
    return read_pnpm(ask(["pnpm", "audit", "--json"], SERVER))


def pip() -> list[Notice]:
    """The packages of the AI service, those of its tests, and those of pip-audit itself."""
    files = {AI / "requirements.txt": "/w/run.txt", AI / "requirements-dev.txt": "/w/test.txt", AUDIT / "requirements.txt": "/w/audit.txt"}
    script = (
        "pip install --quiet --no-cache-dir --require-hashes --only-binary=:all: --root-user-action=ignore -r /w/audit.txt >&2"
        " && for list in run test audit; do pip-audit --disable-pip --require-hashes --progress-spinner off -f json -r /w/$list.txt > /tmp/$list.json; done"
        " ; python -c \"import json; print(json.dumps({'dependencies': ["
        "one for name in ('run', 'test', 'audit') for one in json.load(open(f'/tmp/{name}.json'))['dependencies']]}))\""
    )
    return read_pip(ask(in_container(PYTHON_IMAGE, files, "sh", "-c", script), ROOT))


def main() -> int:
    sys.stdout.reconfigure(encoding="utf-8")
    notices, silent = [], []
    for name, tool in (("PHP (composer)", composer), ("JavaScript (pnpm)", pnpm), ("Python (pip-audit)", pip)):
        try:
            found = tool()
            notices += found
            print(f"{name}: {len(found)} notices")
        except NotAsked as why:
            silent.append(f"{name}: {why}")

    red, said = judge(list(dict.fromkeys(notices)), json.loads(EXCEPTIONS.read_text(encoding="utf-8")), datetime.now(timezone.utc).date())
    for line in said:
        print(f"  {line}")
    for line in red:
        print(f"  RED  {line}")
    for line in silent:
        print(f"  NO ANSWER  {line}")
    if red:
        print("RED: renew the package, or write an exception with a reason and an end date.")
        return 1
    if silent:
        print("RED: a tool gave no answer, so nobody knows.")
        return 2
    print("No known hole that is red.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
