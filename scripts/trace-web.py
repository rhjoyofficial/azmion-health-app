"""The trace of the web part (plan-WP-26, part 1): every requirement, where it is built, which test proves it, or "missing".

Usage (repo root):  python scripts/trace-web.py            write sdlc/0001-health-app-build/trace-WP-26.md
                    python scripts/trace-web.py --check    regenerate in memory; fail on any difference or fault

What it reads, all of it from files:
  the list        requirements.md (FR, BR, NFR, CR) and the web screens of spec/06 (WB, DC, AD, DOC)
  the map         trace-WP-26.txt: one line for each of them, written by a person
  the code        every path and every test of the map must exist, and a test must hold at least one case
Signs that do not come from the map, so that a wrong line of it is found:
  tables whose model no code uses; a requirement such a model names may not be called "built"
  settings that no code reads; rows of the personal data map that are not implemented (a fault, unless they come
  later and a test says that nothing writes there)
  pages that call themselves a placeholder; screens whose page names them; addresses of spec/05 for the phone apps that the contract does not have
It proves that a test exists and holds cases, not that the test is a good one: that was read by a person (plan-WP-26, part 1).
A requirement without a line, a line without a requirement, a dead path and a contradiction are faults: exit 1.
"""

from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SDLC = ROOT / "sdlc/0001-health-app-build"
SERVER = ROOT / "apps/server"
MAP = SDLC / "trace-WP-26.txt"
OUT = SDLC / "trace-WP-26.md"
STATES = {"built", "half", "missing", "app", "rule", "measure", "page"}
GROUPS = {
    "FND": "Foundation", "ACC": "Accounts, family, consent", "DOC": "Doctors", "BKG": "Find and book", "CALL": "Calls",
    "RX": "Prescription", "VLT": "Health record", "PAY": "Payments", "NTF": "Messages, trust, support",
    "DPT": "Doctor portal", "ADM": "Admin", "AID": "AI of the doctor", "AIP": "AI of the patient", "SVC": "Services",
    "BNC": "Perks", "EDU": "Health videos", "WEB": "Website and apps",
}
CASE = re.compile(r"^\s*(?:it|test|everyLook(?:Of)?)(?:\.each\([^\n]*)?\(", re.M)
CHECK = re.compile(r"\bassert\.\w+\(")  # the journeys are plain scripts: their checks are counted

faults: list[str] = []


def text(path: Path) -> str:
    return path.read_text(encoding="utf-8", errors="ignore")


def cells(row: str) -> list[str]:
    return [c.strip() for c in row.strip().strip("|").split("|")]


def requirements() -> dict[str, tuple[str, str]]:
    """id -> (weight M, S, C or -, the words)"""
    found: dict[str, tuple[str, str]] = {}
    for line in text(SDLC / "requirements.md").splitlines():
        match = re.match(r"\| (?:\*\*)?((?:FR-[A-Z]+|BR|NFR|CR)-\d+)\b", line)
        if not match:
            continue
        row = cells(line)
        key = match.group(1)
        if key in found:
            faults.append(f"{key}: twice in requirements.md")
        if key.startswith("FR-"):
            found[key] = (row[2], row[1])
        elif key.startswith("BR-"):
            found[key] = ("-", row[1])
        elif key.startswith("NFR-"):
            found[key] = ("-", f"{row[0].split(' ', 1)[1]}: {row[1]}")
        else:
            found[key] = ("-", row[2])
    return found


def screens() -> dict[str, str]:
    found: dict[str, str] = {}
    for line in text(SDLC / "spec/06-screens.md").splitlines():
        match = re.match(r"\| ((?:WB|DC|AD|DOC)-\d+) \| ([^|]+) \|", line)
        if match:
            found.setdefault(match.group(1), match.group(2).strip())
    return found


def page_files() -> list[Path]:
    files = sorted((SERVER / "resources/js/pages").rglob("*.tsx"))
    return [p for p in files if ".test." not in p.name and "/dev/" not in p.as_posix()]


def pages_that_name() -> dict[str, str]:
    named: dict[str, str] = {}
    for path in page_files():
        for key in re.findall(r"\b(?:WB|DC|AD|DOC)-\d+\b", text(path)):
            named.setdefault(key, path.relative_to(SERVER).as_posix())
    return named


def code_path(word: str) -> Path | None:
    for base in (SERVER / "app/Modules", SERVER / "app", SERVER, ROOT):
        for name in (word, f"{word}.php"):
            if (base / name).exists():
                return base / name
    return None


def test_path(word: str) -> Path | None:
    for path in (
        SERVER / f"tests/Feature/{word}Test.php", SERVER / f"tests/{word}Test.php",
        SERVER / f"resources/js/{word}", SERVER / word,
    ):
        if path.is_file():
            return path
    hits = list((SERVER / "resources/js").rglob(f"{word.split('/')[-1]}.test.ts"))
    return hits[0] if word == "design/tokens" and len(hits) == 1 else None


def read_map() -> dict[str, dict]:
    lines: dict[str, dict] = {}
    for number, line in enumerate(text(MAP).splitlines(), 1):
        if not line.strip() or line.startswith("#"):
            continue
        row = [c.strip() for c in line.split("|")]
        if len(row) != 5:
            faults.append(f"{MAP.name}:{number}: {len(row)} fields in place of 5")
            continue
        key, state, code, tests, note = row
        if key in lines:
            faults.append(f"{key}: twice in {MAP.name}")
        if state not in STATES:
            faults.append(f"{key}: no such state '{state}'")
        entry = {"state": state, "note": note, "code": [], "tests": []}
        for word in [] if code == "-" else code.split():
            path = code_path(word)
            if path is None:
                faults.append(f"{key}: no such code: {word}")
            else:
                entry["code"].append(path)
        for word in [] if tests == "-" else tests.split():
            path = test_path(word)
            if path is None:
                faults.append(f"{key}: no such test: {word}")
                continue
            count = len((CHECK if path.suffix == ".mjs" else CASE).findall(text(path)))
            if count == 0:
                faults.append(f"{key}: no case in {word}")
            entry["tests"].append(path)
        if state in ("built", "page") and not (entry["code"] and entry["tests"]):
            faults.append(f"{key}: '{state}' without code or without a test")
        if state in ("built", "page") and any(map(placeholder, entry["code"])):
            faults.append(f"{key}: '{state}', but its page is a placeholder")
        if state in ("half", "missing", "app", "measure") and not note:
            faults.append(f"{key}: '{state}' without a word why")
        if state == "missing" and (entry["code"] or entry["tests"]):
            faults.append(f"{key}: 'missing', but names code")
        lines[key] = entry
    return lines


def placeholder(path: Path) -> bool:
    return path.suffix == ".tsx" and "placeholder until" in text(path)[:400]


def models_nobody_uses() -> list[tuple[str, list[str]]]:
    php = {p: text(p) for p in (SERVER / "app").rglob("*.php")}
    found = []
    for path, words in sorted(php.items()):
        if path.parent.name != "Models" or "Modules" not in path.parts or " extends " not in words:
            continue
        name = path.stem
        table = re.search(r"\$table = '([a-z_]+)'", words)
        table_name = table.group(1) if table else re.sub(r"(?<!^)(?=[A-Z])", "_", name).lower() + "s"
        used = any(
            other.parent.name != "Models" and (
                re.search(rf"\\Models\\{name};|\b{name}::", body) or re.search(rf"table\('{table_name}\b", body)
            )
            for other, body in php.items()
        )
        if not used:
            found.append((name, sorted(set(re.findall(r"FR-[A-Z]+-\d+", words)))))
    return found


def settings_nobody_reads() -> list[str]:
    """Settings without a reader. SettingsOnThePageTest compares this list of the app with the code."""
    listed = text(SERVER / "app/Core/Settings/SettingsWithoutEffect.php").split("const array KEYS = [", 1)[1].split("];", 1)[0]
    return sorted(re.findall(r"'([a-z_0-9]+(?:\.[a-z_0-9]+)+)'", listed))


def personal_rows_open() -> list[str]:
    """Rows of the map without an export and an eraser. One that says `later` is taken only when its table is guarded by the test that
    fails as soon as code writes there; every other one is a fault."""
    guard = SERVER / "tests/Architecture/OpenPersonRowsTest.php"
    guarded = re.search(r"expect\(\$open\)->toBe\(\[(.*?)\]\)", text(guard)) if guard.exists() else None
    tables = re.findall(r"'([a-z_]+)'", guarded.group(1)) if guarded else []
    later = []
    for row, rest in re.findall(r"^\s*'([a-z_.]+)' => \[.*'implemented' => false(.*)$", text(SERVER / "database/data/person-data-map.php"), re.M):
        if "'later' => 'nothing writes here: " in rest and row.split(".")[0] in tables:
            later.append(row)
        else:
            faults.append(f"the row {row} of the personal data map has no export and no eraser, and no test that nothing writes there")
    return later


def api_for_the_apps() -> tuple[int, list[tuple[str, int, int]]]:
    """Addresses of spec/05 that a phone app needs (not /admin, /hw, /partner, webhooks, internal) against the contract."""
    have: set[tuple[str, str]] = set()
    path = None
    for line in text(SERVER / "openapi/openapi.yaml").splitlines():
        match = re.match(r"^    '?(/[^':]*)'?:", line)
        if match:
            path = re.sub(r"\{[^}]*\}", "{}", match.group(1))
        match = re.match(r"^        (get|post|put|patch|delete):", line)
        if match and path:
            have.add((match.group(1).upper(), path))
    rows: dict[str, list[bool]] = {}
    module = ""
    for line in text(SDLC / "spec/05-api.md").splitlines():
        heading = re.match(r"### M\d\d\w? (.+)", line)
        if heading:
            module = heading.group(1)
        row = cells(line)
        if len(row) < 4 or not re.match(r"(GET|POST|PUT|PATCH|DELETE)\b", row[0]) or not row[1].strip("` ").startswith("/"):
            continue
        address = re.sub(r"\{[^}]*\}", "{}", row[1].strip("` ").split(" ")[0])
        if re.match(r"/(admin|hw|partner|webhooks|internal|integrations)\b", address):
            continue
        for method in re.findall(r"GET|POST|PUT|PATCH|DELETE", row[0]):
            rows.setdefault(module, []).append((method, address) in have)
    return len(have), [(m, sum(r), len(r)) for m, r in rows.items() if not all(r)]


def short(words: str, limit: int = 110) -> str:
    words = re.sub(r"\*\*|`", "", words)
    return words if len(words) <= limit else words[:limit].rsplit(" ", 1)[0] + " ..."


def name_of(path: Path) -> str:
    plain = path.relative_to(ROOT).as_posix()
    for head in ("apps/server/app/Modules/", "apps/server/app/", "apps/server/tests/Feature/", "apps/server/resources/js/",
                 "apps/server/", ""):
        if plain.startswith(head):
            plain = plain[len(head):]
            break
    return re.sub(r"\.php$", "", plain)


def main(argv: list[str]) -> int:
    wanted, shown = requirements(), screens()
    lines, named = read_map(), pages_that_name()
    for key in wanted:
        if key not in lines:
            faults.append(f"{key}: no line in {MAP.name}")
    for key in lines:
        if key not in wanted and key not in shown:
            faults.append(f"{key}: a line for nothing")
    for key in shown:
        if key in lines and lines[key]["state"] == "missing" and key in named:
            faults.append(f"{key}: 'missing', but {named[key]} names it")
        if key not in lines and key not in named:
            faults.append(f"{key} {shown[key]}: no page names it and the map has no line")

    unused = models_nobody_uses()
    for model, ids in unused:
        for key in ids:
            if lines.get(key, {}).get("state") == "built" and not any(
                    lines.get(k, {}).get("state") in ("missing", "half") for k in ids):
                faults.append(f"{key}: 'built', but nothing uses {model}")

    def count(head: str, state: str) -> int:
        return sum(1 for k in wanted if k.startswith(head) and lines.get(k, {}).get("state") == state)

    page = [
        "# Trace of the web part: every requirement, where it is built, which test proves it",
        "",
        "Written by `python scripts/trace-web.py` from the files; do not change it by hand. The words come from `requirements.md`, the lines "
        "from `trace-WP-26.txt`. What to do about the gaps stands in `plan-WP-26.md`, part 1.",
        "",
        "| Kind | Built | Half | Missing | Phone apps | To be measured | Decision only | All |",
        "|---|---|---|---|---|---|---|---|",
    ]
    for head, label in (("FR-", "Functional"), ("BR-", "Business rules"), ("NFR-", "Non-functional"), ("CR-", "Change requests")):
        numbers = [count(head, s) for s in ("built", "half", "missing", "app", "measure", "rule")]
        page.append(f"| {label} | " + " | ".join(map(str, numbers)) + f" | {sum(1 for k in wanted if k.startswith(head))} |")
    no_page = [k for k in shown if lines.get(k, {}).get("state") == "missing"]
    page += ["", f"Web screens of spec/06: {len(shown)}, with a page {len(shown) - len(no_page)}, without one {len(no_page)}: "
             + ", ".join(f"{k} {shown[k]}" for k in no_page) + ".", ""]

    for state, title in (("missing", "Missing"), ("half", "Only half")):
        page += [f"## {title}", "", "| Id | Weight | What | What is there and what is not |", "|---|---|---|---|"]
        page += [f"| {k} | {wanted[k][0]} | {short(wanted[k][1])} | {lines[k]['note']} |"
                 for k in wanted if lines.get(k, {}).get("state") == state]
        page.append("")

    described, modules = api_for_the_apps()
    page += [
        "## Signs found in the code itself", "",
        "- **Tables whose model nothing uses:** " + ", ".join(f"{m} ({', '.join(i) or 'no id'})" for m, i in unused) + ".",
        "- **Pages that are a placeholder:** " + (", ".join(f"`{name_of(p)}`" for p in page_files() if placeholder(p)) or "none") + ".",
        "- **Settings that nothing reads:** " + ", ".join(f"`{k}`" for k in settings_nobody_reads())
        + ". They stand on no page of the office.",
        "- **Rows of the personal data map that come later:** " + (", ".join(personal_rows_open()) or "none")
        + ". Nothing writes there; OpenPersonRowsTest fails as soon as something does.",
        f"- **Addresses for the phone apps:** the contract describes {described}. Of those spec/05 names for patients and doctors these "
        "are not there yet: " + "; ".join(f"{m} {n - h} of {n}" for m, h, n in modules) + ". A page of the web does not need them (WP-27).",
        "",
    ]

    def table(keys: list[str]) -> list[str]:
        rows = ["| Id | Weight | What | State | Where | Proved by |", "|---|---|---|---|---|---|"]
        for k in keys:
            entry = lines.get(k)
            if entry is None:
                rows.append(f"| {k} | {wanted[k][0]} | {short(wanted[k][1], 70)} | **no line** | | |")
                continue
            state = entry["state"] if entry["state"] == "built" else f"**{entry['state']}**"
            rows.append(
                f"| {k} | {wanted[k][0]} | {short(wanted[k][1], 70)} | {state} | {', '.join(map(name_of, entry['code'])) or '-'} | "
                f"{', '.join(map(name_of, entry['tests'])) or '-'} |")
        return rows + [""]

    for code, title in GROUPS.items():
        page += [f"## {title}", ""] + table([k for k in wanted if k.startswith(f"FR-{code}-")])
    for head, title in (("BR-", "Business rules"), ("NFR-", "Non-functional requirements"), ("CR-", "Change requests")):
        page += [f"## {title}", ""] + table([k for k in wanted if k.startswith(head)])
    notes = [k for k in wanted if lines.get(k, {}).get("note") and lines[k]["state"] in ("built", "app", "measure", "rule")]
    page += ["## Notes", ""] + [f"- {k}: {lines[k]['note']}" for k in notes] + [""]
    page += ["## Web screens", "", "| Screen | What | Page |", "|---|---|---|"]
    for k, title in shown.items():
        entry = lines.get(k)
        where = named.get(k) or (", ".join(p.relative_to(SERVER).as_posix() for p in entry["code"]) if entry and entry["code"] else None)
        page.append(f"| {k} | {title} | {where or '**missing**: ' + (entry['note'] if entry else '')} |")
    body = "\n".join(page).rstrip() + "\n"

    for fault in faults:
        print(f"FAULT {fault}", file=sys.stderr)
    print(f"{len(wanted)} requirements, {len(shown)} screens, {len(faults)} faults; functional: {count('FR-', 'built')} built, "
          f"{count('FR-', 'half')} half, {count('FR-', 'missing')} missing, {count('FR-', 'app')} phone apps")
    if "--check" in argv:
        if not OUT.exists() or text(OUT) != body:
            print(f"{OUT.name} is not what the files say: run python scripts/trace-web.py", file=sys.stderr)
            return 1
        return 1 if faults else 0
    if not faults:
        OUT.write_text(body, encoding="utf-8", newline="\n")
    return 1 if faults else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
