"""Read the table definitions of spec/02 (data model) and write them as JSON for SpecColumnsTest.

Usage (repo root):  python scripts/spec-columns.py           (default: sections 2 to 17)
                    python scripts/spec-columns.py --check   (regenerate in memory; fail on any difference, plan-WP-05 R12)
The numbers are spec/02 section numbers (2 = M01 ... 17 = M16). Output:
apps/server/tests/Schema/spec02-columns.json  ->  {table: {"append_only": bool, "has_id": bool,
"columns": {column: {"type": str, "nullable": bool}}}}

spec/02 writes a table in one of two shapes, and this reads both:
  1. a markdown table  | Column | Type | Null | Notes |
  2. a prose line      Columns: a uuid NOT NULL FK x, b text NULL, c, d timestamptz NULL, ...
"name_en, name_bn | text" and "accepted_at, revoked_at timestamptz NULL" share one type;
"disabled_at, disabled_reason | timestamptz, text" pair names with types.
Tables built by an earlier WP (the kit tables) are skipped by name. The script never guesses: a chunk it
cannot read is printed as a warning, and the run fails if any warning is left.
"""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SPEC = ROOT / "sdlc/0001-health-app-build/spec/02-data-model.md"
OUT = ROOT / "apps/server/tests/Schema/spec02-columns.json"

# Built by WP-02 (core kit); its own tests cover them.
KIT_TABLES = {
    "audit_logs", "audit_seals", "access_logs", "idempotency_keys", "files", "sample_data_runs",
    "setting_definitions", "settings", "setting_changes", "rule_sets", "ledger_accounts", "journal_entries",
    "journal_lines", "ledger_balances", "notification_templates", "notifications",
}

TYPES = {
    "uuid": "uuid", "text": "text", "citext": "citext", "bytea": "bytea", "boolean": "bool",
    "smallint": "int2", "integer": "int4", "bigint": "int8", "date": "date", "timestamptz": "timestamptz",
    "jsonb": "jsonb", "inet": "inet", "text[]": "_text", "uuid[]": "_uuid", "tstzrange": "tstzrange",
    "time": "time", "time[]": "_time",
}

# spec/02 lines that state no NULL / NOT NULL. Each is a lead decision written in a plan (plan-WP-04 decision list,
# plan-WP-05 decision 14): the first event has no earlier status, every event has a new one.
STATED_HERE = {
    ("complaint_events", "from_status"): True,
    ("complaint_events", "to_status"): False,
    ("incident_events", "from_status"): True,
    ("incident_events", "to_status"): False,
    ("service_order_events", "from_status"): True,
    ("service_order_events", "to_status"): False,
}


def pg_type(t: str) -> str | None:
    """Spec type -> PostgreSQL type name; numeric(p,s) and char(n) keep only the base name."""
    if t in TYPES:
        return TYPES[t]
    if re.fullmatch(r"numeric\(\d+,\d+\)", t):
        return "numeric"
    if re.fullmatch(r"char\(\d+\)", t):
        return "bpchar"
    return None

TYPE_RE = r"(?:numeric\(\d+,\d+\)|char\(\d+\)|time\[\]|uuid\[\]|text\[\]|uuid|text|citext|bytea|boolean|smallint|integer|bigint|date|timestamptz|jsonb|inet|tstzrange|time)"
warnings: list[str] = []


def opens_or_closes_quote(text: str, i: int, quote: bool) -> bool:
    """An apostrophe opens a SQL literal only after a non-letter, so "patient's" is not a quote."""
    if text[i] != "'":
        return False
    return quote or i == 0 or not text[i - 1].isalnum()


def split_top_level(text: str) -> list[str]:
    """Split on commas that are not inside brackets or quotes."""
    parts, depth, quote, cur = [], 0, False, ""
    for i, ch in enumerate(text):
        if opens_or_closes_quote(text, i, quote):
            quote = not quote
        elif not quote and ch in "([{":
            depth += 1
        elif not quote and ch in ")]}":
            depth -= 1
        if ch == "," and depth == 0 and not quote:
            parts.append(cur.strip())
            cur = ""
        else:
            cur += ch
    if cur.strip():
        parts.append(cur.strip())
    return parts


# Sentences spec/02 writes INSIDE a column list (not at its end). They are cut out before the list is read, so the
# columns after them are not lost. Each entry: (table, exact start of the sentence, exact end of the sentence).
INNER_SENTENCES = [
    ("payments", "Wallet use and free checkouts are NEVER", "(RT-45). "),
]


def prose_columns(table: str, line: str) -> dict:
    body = line.split("Columns:", 1)[1]
    for t, start, end in INNER_SENTENCES:
        if t == table and start in body:
            head, rest = body.split(start, 1)
            # The sentence sits between two columns: put the comma back that separates them.
            body = head.rstrip().rstrip(".") + ", " + rest.split(end, 1)[1]
    # The list ends at the first ". " outside brackets that starts a new sentence (UNIQUE, Index, PK, Rule ...).
    depth, quote, end = 0, False, len(body)
    for i, ch in enumerate(body):
        if opens_or_closes_quote(body, i, quote):
            quote = not quote
        elif not quote and ch in "([{":
            depth += 1
        elif not quote and ch in ")]}":
            depth -= 1
        elif ch == "." and depth == 0 and not quote and body[i + 1:i + 2] in (" ", "") and re.match(r"\s*([A-Z]|$)", body[i + 1:]):
            end = i
            break
    columns, pending = {}, []
    for chunk in split_top_level(body[:end]):
        m = re.match(r"^([a-z_][a-z0-9_]*)\s+(" + TYPE_RE + r")(?=\s|$)(.*)$", chunk, re.S)
        if m:
            name, typ, rest = m.groups()
            if re.match(r"\s*NOT NULL\b", rest):
                nullable = False
            elif re.match(r"\s*NULL\b", rest):
                nullable = True
            elif (table, name) in STATED_HERE:
                nullable = STATED_HERE[(table, name)]
            else:
                warnings.append(f"{table}.{name}: NULL or NOT NULL not stated right after the type")
                nullable = True
            for n in pending + [name]:
                if (table, n) in STATED_HERE:
                    nullable = STATED_HERE[(table, n)]
                columns[n] = {"type": pg_type(typ), "nullable": nullable}
            pending = []
        elif re.fullmatch(r"[a-z_][a-z0-9_]*", chunk):
            pending.append(chunk)
        elif re.match(r"^(CHECK|UNIQUE|PK|Index|EXCLUDE)\b", chunk):
            continue
        elif chunk == "created_at (PK with id)":
            continue  # a common column (section 1), named only because it is part of the partitioned key
        else:
            warnings.append(f"{table}: cannot read chunk [{chunk[:80]}]")
    if pending:
        warnings.append(f"{table}: names without a type {pending}")
    return columns


def table_rows(table: str, rows: list[str]) -> dict:
    columns = {}
    for row in rows:
        cells = [c.strip() for c in row.strip().strip("|").split("|")]
        if len(cells) < 3 or cells[0] in ("Column", "---") or set(cells[0]) <= {"-"}:
            continue
        names = [n.strip() for n in cells[0].split(",")]
        types = [t.strip() for t in split_top_level(cells[1])]
        nullable = cells[2].strip() != "NOT NULL"
        if len(types) == 1:
            types = types * len(names)
        if len(types) != len(names):
            warnings.append(f"{table}: names {names} and types {types} do not pair")
            continue
        for n, t in zip(names, types):
            if pg_type(t) is None:
                warnings.append(f"{table}.{n}: unknown type [{t}]")
                continue
            columns[n] = {"type": pg_type(t), "nullable": nullable}
    return columns


def main(sections: list[int], check: bool) -> int:
    lines = SPEC.read_text(encoding="utf-8").splitlines()
    result: dict[str, dict] = {}
    section = None
    i = 0
    while i < len(lines):
        line = lines[i]
        sm = re.match(r"^## (\d+)\. ", line)
        if sm:
            section = int(sm.group(1))
        tm = re.match(r"^### `([a-z_]+)`(.*)$", line)
        if tm and section in sections and tm.group(1) not in KIT_TABLES:
            table, head = tm.group(1), tm.group(2)
            block = []
            i += 1
            while i < len(lines) and not lines[i].startswith("### ") and not lines[i].startswith("## "):
                block.append(lines[i])
                i += 1
            rows = [b for b in block if b.startswith("|")]
            prose = [b for b in block if "Columns:" in b]
            columns = table_rows(table, rows) if rows else {}
            for p in prose:
                columns.update(prose_columns(table, p))
            if not columns:
                warnings.append(f"{table}: no columns found")
            text = " ".join(block)
            has_id = not re.search(r"\(no `id`\)", text) and not re.search(r"\bPK \((?!id\b)", text)
            # APPEND-ONLY is written in the heading, or as its own sentence in the body (call_messages).
            append_only = "APPEND-ONLY" in head or re.search(r"(^|\. )APPEND-ONLY\.", text) is not None
            result[table] = {"append_only": append_only, "has_id": has_id, "columns": columns}
            continue
        i += 1

    for w in warnings:
        print("WARNING", w, file=sys.stderr)
    if warnings:
        return 1
    # indent=4 matches the repo formatter (vp fmt), so scripts/check.ps1 stays green after a regenerate.
    text = json.dumps(result, indent=4, ensure_ascii=False, sort_keys=True) + "\n"
    summary = f"{len(result)} tables, {sum(len(t['columns']) for t in result.values())} columns"
    if check:
        if not OUT.exists() or OUT.read_text(encoding="utf-8") != text:
            print(f"{OUT.relative_to(ROOT)} differs from spec/02: run python scripts/spec-columns.py", file=sys.stderr)
            return 1
        print(f"{summary}: {OUT.relative_to(ROOT)} matches spec/02")
        return 0
    OUT.parent.mkdir(parents=True, exist_ok=True)
    # newline="\n": on Windows, text mode would write CRLF.
    with OUT.open("w", encoding="utf-8", newline="\n") as fh:
        fh.write(text)
    print(f"{summary} -> {OUT.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    args = sys.argv[1:]
    check = "--check" in args
    numbers = [int(a) for a in args if a != "--check"]
    sys.exit(main(numbers or list(range(2, 18)), check))
