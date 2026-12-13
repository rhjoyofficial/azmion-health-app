"""Read the settings catalogue of spec/08 section 2 and write it as JSON for SettingCatalogueTest (plan-WP-05 decision 19).

Usage (repo root):  python scripts/spec-settings.py           write apps/server/tests/Schema/spec08-settings.json
                    python scripts/spec-settings.py --check   regenerate in memory; fail on any difference (R12)

One entry per spec row (196). Each entry:
  section   "2.1" ... "2.20" (2.18 is a list of data tables, not settings, and is skipped)
  type      as written in the Type column
  scopes    scope letters (G, S, D, A, R); section 2.16 has no Scope column and is global (the section says so)
  who       role codes written outside brackets (ADM, ML, CE); who_adm_now = the cell says "(ADM now)"
  step_up   the Who cell says "(step-up)"
  effect    now | new
  default   parsed for int / bp / money_taka / duration (leading whole number), bool, enum, text, text_list,
            int_list and json; null for file (the cell names the bundled mark)
  min, max  parsed "N to M" ranges of number types
  allowed   enum values when the Allowed cell is a plain list (null when it names something else)
  items, each   "N to M items" and "each N to M" of list types, when the cell says so
  default_text, allowed_text   the cells as written, so a reader never needs the spec open
The one row `rate_limits.<limiter>` also carries `limiters`: limiter name -> default value. Three values are written in
spec/08 itself as JSON (otp_send, api, ai_helper); the other eleven come from spec/03 section 8.3, read by the rules in
`limiter_value()`. The script never guesses: a cell it cannot read is a warning, and any warning fails the run.
"""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SPEC08 = ROOT / "sdlc/0001-health-app-build/spec/08-settings-rules.md"
SPEC03 = ROOT / "sdlc/0001-health-app-build/spec/03-permissions-security.md"
OUT = ROOT / "apps/server/tests/Schema/spec08-settings.json"

NUMBER_TYPES = {"int", "bp", "money_taka", "duration"}
TYPES = NUMBER_TYPES | {"bool", "text", "text_list", "int_list", "enum", "json", "file"}
SCOPES = {"G", "S", "D", "A", "R"}
ROLES = {"ADM", "ML", "CE"}

warnings: list[str] = []


def cells(row: str) -> list[str]:
    return [c.strip() for c in row.strip().strip("|").split("|")]


def unquote(cell: str) -> str:
    return cell.strip().strip("`").strip()


def outside_brackets(text: str) -> str:
    out, depth = "", 0
    for ch in text:
        if ch == "(":
            depth += 1
        elif ch == ")":
            depth -= 1
        elif depth == 0:
            out += ch
    return out


def leading_json(key: str, text: str):
    try:
        value, _ = json.JSONDecoder().raw_decode(text.strip())
        return value
    except json.JSONDecodeError:
        warnings.append(f"{key}: default is not JSON [{text[:60]}]")
        return None


def plain_list(key: str, text: str) -> list[str] | None:
    """[a, b, c] or a, b, c (with an optional note in brackets after the list) -> ["a", "b", "c"]."""
    text = text.strip()
    if text.startswith("["):
        depth, end = 0, -1
        for i, ch in enumerate(text):
            depth += ch == "["
            depth -= ch == "]"
            if depth == 0:
                end = i
                break
        if end < 0:
            warnings.append(f"{key}: list without its closing bracket")
            return None
        inner = text[1:end].strip()
        if inner == "":
            return []
        if inner.startswith('"'):
            return leading_json(key, text[: end + 1])
        return [i.strip() for i in inner.split(",")]
    if re.fullmatch(r"[A-Za-z0-9_/.\-]+(, [A-Za-z0-9_/.\-]+)+", text):
        return [i.strip() for i in text.split(",")]
    return None


def parse_default(key: str, typ: str, text: str):
    if typ in NUMBER_TYPES:
        m = re.match(r"(\d+)\b", text)
        if not m:
            warnings.append(f"{key}: no whole number at the start of the default [{text}]")
            return None
        return int(m.group(1))
    if typ == "bool":
        m = re.match(r"(true|false)\b", text)
        if not m:
            warnings.append(f"{key}: bool default is not true or false [{text}]")
            return None
        return m.group(1) == "true"
    if typ == "enum":
        m = re.fullmatch(r"([A-Za-z0-9_]+)", text)
        if not m:
            warnings.append(f"{key}: enum default is not one word [{text}]")
            return None
        return m.group(1)
    if typ == "text":
        return "" if text.startswith("empty") else text
    if typ in ("text_list", "int_list"):
        value = plain_list(key, text)
        if value is None:
            warnings.append(f"{key}: cannot read the list default [{text[:60]}]")
            return None
        if typ == "int_list":
            if not all(re.fullmatch(r"\d+", str(v)) for v in value):
                warnings.append(f"{key}: int_list default holds a non-number")
                return None
            return [int(v) for v in value]
        return value
    if typ == "json":
        return leading_json(key, text)
    return None  # file: the default names the bundled mark, not a value


def parse_range(key: str, typ: str, text: str) -> tuple[int | None, int | None]:
    if typ not in NUMBER_TYPES:
        return None, None
    m = re.match(r"(\d+)(?: \([^)]*\))? to (\d+)\b", text)
    if not m:
        warnings.append(f"{key}: no 'N to M' range at the start of Allowed [{text}]")
        return None, None
    return int(m.group(1)), int(m.group(2))


def limiter_parts(name: str, text: str) -> list[tuple[int, int, list[str | None]]] | None:
    """One spec/03 8.3 default -> the setting value. Shape rules (the same as the three JSON examples of spec/08):
    - one count and one window          -> [count, minutes]                       ("120 per minute per user")
    - several counts for different whos -> {"per_<who>": [count, minutes], ...}  ("5 per phone ...; 10 per device and per IP ...")
    "per code" without a window is the attempt limit of one code, held by the settings otp.max_attempts and
    pin.max_attempts (spec/08 2.10), so it is not part of the limiter. Windows: minute 1, hour 60, day 1440, "N min" N."""
    window_words = {"minute": 1, "hour": 60, "day": 1440}
    who_words = {"phone number": "phone", "health worker": "user", "phone": "phone", "device": "device", "IP": "ip",
                 "user": "user", "account": "account", "source": "source"}
    parts = []
    for segment in text.split(";"):
        segment = segment.replace("per code / ", "").strip()
        m = re.match(r"(\d+) (?:messages )?(.*)$", segment)
        if not m:
            warnings.append(f"rate_limits.{name}: cannot read [{segment}]")
            return None
        count, rest = int(m.group(1)), m.group(2)
        w = re.search(r"per (\d+) min\b", rest)
        minutes = int(w.group(1)) if w else None
        if minutes is None:
            for word, value in window_words.items():
                if re.search(rf"per {word}\b", rest):
                    minutes = value
        if minutes is None:
            warnings.append(f"rate_limits.{name}: no window in [{segment}]")
            return None
        whos = []
        for found in re.findall(r"per (phone number|health worker|phone|device|IP|user|account|source)\b", rest):
            whos.append(who_words[found])
        parts.append((count, minutes, whos or [None]))
    return parts


def limiter_value(name: str, parts: list[tuple[int, int, list[str | None]]]):
    """Shape of a limiter value from its parts (rules in limiter_parts)."""
    if len(parts) == 1 and len(parts[0][2]) == 1:
        return [parts[0][0], parts[0][1]]
    value = {}
    for count, minutes, whos in parts:
        for who in whos:
            if who is None or f"per_{who}" in value:
                warnings.append(f"rate_limits.{name}: two counts with no distinct who")
                return None
            value[f"per_{who}"] = [count, minutes]
    return value


def read_limiters(row_text: str) -> dict:
    names_m = re.search(r"\(limiters: ([a-z_, ]+);", row_text)
    if not names_m:
        warnings.append("rate_limits.<limiter>: limiter list not found in the Source cell")
        return {}
    names = [n.strip() for n in names_m.group(1).split(",")]
    examples = {m.group(1): leading_json(f"rate_limits.{m.group(1)}", m.group(2))
                for m in re.finditer(r"`rate_limits\.([a-z_]+)` = (\{[^`]*?\}|\[[^`]*?\])", row_text)}

    spec03 = {}
    lines = SPEC03.read_text(encoding="utf-8").splitlines()
    start = next(i for i, l in enumerate(lines) if l.startswith("### 8.3 "))
    for line in lines[start + 1:]:
        if line.startswith("### "):
            break
        if not line.startswith("| `"):
            continue
        c = cells(line)
        for limiter in re.findall(r"`([a-z_]+)`", c[0]):
            spec03[limiter] = c[1]

    result = {}
    for name in names:
        if name not in spec03:
            warnings.append(f"rate_limits.{name}: not in spec/03 section 8.3")
            continue
        parts = limiter_parts(name, spec03[name])
        if parts is None:
            continue
        if name in examples:
            # spec/08 writes this value itself; it wins, and must say the same counts and windows as spec/03.
            from03 = [n for count, minutes, whos in parts for _ in whos for n in (count, minutes)]
            if sorted(from03) != sorted(flat_numbers(examples[name])):
                warnings.append(f"rate_limits.{name}: spec/08 example {examples[name]} and spec/03 [{spec03[name]}] differ")
            result[name] = examples[name]
        else:
            result[name] = limiter_value(name, parts)
    if len(names) != len(set(names)) or len(result) != 14:
        warnings.append(f"rate_limits.<limiter>: expected 14 limiters, found {len(result)}")
    return result


def flat_numbers(value) -> list[int]:
    """Counts and windows of a limiter value, for comparing an example with spec/03. {"hour":30,"day":200}
    reads as 30 per 60 minutes and 200 per 1440."""
    if isinstance(value, list):
        return list(value)
    if isinstance(value, dict):
        out = []
        for k, v in value.items():
            if isinstance(v, list):
                out += v
            else:
                out += [v, {"minute": 1, "hour": 60, "day": 1440}[k]]
        return out
    return []


def main(check: bool) -> int:
    lines = SPEC08.read_text(encoding="utf-8").splitlines()
    result: dict[str, dict] = {}
    section = None
    header: list[str] = []
    in_catalogue = False
    for line in lines:
        if line.startswith("## "):
            in_catalogue = line.startswith("## 2. ")
            continue
        sm = re.match(r"^### (2\.\d+) ", line)
        if sm:
            section = sm.group(1)
            header = []
            continue
        if not in_catalogue or section is None or section == "2.18" or not line.startswith("|"):
            continue
        c = cells(line)
        if c[0] == "Key":
            header = c
            continue
        if set(c[0]) <= {"-"}:
            continue
        if not header:
            warnings.append(f"{section}: a row before its header [{line[:60]}]")
            continue
        row = dict(zip(header, c))
        key = unquote(row["Key"])
        typ = row["Type"].strip()
        if typ not in TYPES:
            warnings.append(f"{key}: unknown type [{typ}]")
            continue
        if key in result:
            warnings.append(f"{key}: listed twice")
        scopes = [s.strip() for s in row["Scope"].split(",")] if "Scope" in row else ["G"]
        if not set(scopes) <= SCOPES:
            warnings.append(f"{key}: unknown scope {scopes}")
        who_cell = row["Who"]
        who = [w.strip() for w in outside_brackets(who_cell).split(",") if w.strip()]
        if not who or not set(who) <= ROLES:
            warnings.append(f"{key}: unknown Who [{who_cell}]")
        effect = row["Effect"].strip()
        if effect not in ("now", "new"):
            warnings.append(f"{key}: unknown effect [{effect}]")

        default_text, allowed_text = row["Default (sample)"], row["Allowed"]
        entry = {
            "section": section,
            "type": typ,
            "scopes": scopes,
            "who": who,
            "who_adm_now": "(ADM now)" in who_cell,
            "step_up": "(step-up)" in who_cell,
            "effect": effect,
            "default": None,
            "min": None,
            "max": None,
            "allowed": None,
            "default_text": default_text,
            "allowed_text": allowed_text,
        }
        if key == "rate_limits.<limiter>":
            entry["limiters"] = read_limiters(line)
        else:
            entry["default"] = parse_default(key, typ, default_text)
        entry["min"], entry["max"] = parse_range(key, typ, allowed_text)
        if typ == "enum":
            # A one-value list (payments.gateway_fee_on_refund) is a single word.
            single = re.fullmatch(r"[a-z0-9_]+", allowed_text.strip())
            entry["allowed"] = [allowed_text.strip()] if single else plain_list(key, allowed_text)
            if entry["allowed"] is not None and entry["default"] not in entry["allowed"]:
                warnings.append(f"{key}: default {entry['default']} is not in its allowed list")
        if typ in ("text_list", "int_list"):
            items = re.search(r"(\d+) to (\d+) items", allowed_text)
            each = re.search(r"each (\d+) to (\d+)", allowed_text)
            if items:
                entry["items"] = [int(items.group(1)), int(items.group(2))]
            if each:
                entry["each"] = [int(each.group(1)), int(each.group(2))]
        result[key] = entry

    for w in warnings:
        print("WARNING", w, file=sys.stderr)
    if warnings:
        return 1

    # indent=4 matches the repo formatter (vp fmt), so scripts/check.ps1 stays green after a regenerate.
    text = json.dumps(result, indent=4, ensure_ascii=False, sort_keys=True) + "\n"
    summary = f"{len(result)} spec rows, {sum(len(e.get('limiters', {})) or 1 for e in result.values())} keys"
    if check:
        if not OUT.exists() or OUT.read_text(encoding="utf-8") != text:
            print(f"{OUT.relative_to(ROOT)} differs from spec/08: run python scripts/spec-settings.py", file=sys.stderr)
            return 1
        print(f"{summary}: {OUT.relative_to(ROOT)} matches spec/08")
        return 0
    OUT.parent.mkdir(parents=True, exist_ok=True)
    # newline="\n": on Windows, text mode would write CRLF.
    with OUT.open("w", encoding="utf-8", newline="\n") as fh:
        fh.write(text)
    print(f"{summary} -> {OUT.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main("--check" in sys.argv[1:]))
