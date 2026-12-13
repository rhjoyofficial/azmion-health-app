"""Read the permission matrix of spec/03 section 3 and write it as JSON for PermissionCatalogueTest (plan-WP-07
decision 32, the plan-WP-05 R12 pattern of spec-settings.py and spec-columns.py).

Usage (repo root):  python scripts/spec-permissions.py           write apps/server/tests/Schema/spec03-permissions.json
                    python scripts/spec-permissions.py --check   regenerate in memory; fail on any difference

Output:
  roles     the 15 role codes in the column order of every table (PAT ... APR)
  modules   "M01" ... "M16", each with
              title   the heading text after the module code
              notes   the "Notes:" line under the table, as written (null when the table has none)
              rows    one entry per table row, in spec order:
                        action    the Action cell exactly as written
                        letters   role code -> the cell as written: A, O, S, R, N or -, with a trailing * when the
                                  spec points at its note
The script never guesses: a cell it cannot read (an unknown letter, a row with the wrong number of cells, an action
listed twice in one module, a `*` with no Notes line, a dependant cell that is not `-`) is a warning, and any warning
fails the run.
"""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SPEC03 = ROOT / "sdlc/0001-health-app-build/spec/03-permissions-security.md"
OUT = ROOT / "apps/server/tests/Schema/spec03-permissions.json"

ROLES = ["PAT", "FAD", "DEP", "CG", "DOC", "DUT", "SUP", "HW", "PU", "OPS", "FIN", "CE", "ML", "ADM", "APR"]
LETTER = re.compile(r"^[AOSRN-]\*?$")
MODULES = [f"M{n:02d}" for n in range(1, 17)]

warnings: list[str] = []


def cells(row: str) -> list[str]:
    return [c.strip() for c in row.strip().strip("|").split("|")]


def main(check: bool) -> int:
    lines = SPEC03.read_text(encoding="utf-8").splitlines()
    try:
        start = next(i for i, line in enumerate(lines) if line.startswith("## 3. "))
    except StopIteration:
        print("WARNING spec/03 section 3 not found", file=sys.stderr)
        return 1

    modules: dict[str, dict] = {}
    current: dict | None = None
    code = None
    for line in lines[start + 1:]:
        if line.startswith("## "):
            break
        heading = re.match(r"^### (M\d\d) (.+)$", line)
        if heading:
            code = heading.group(1)
            if code in modules:
                warnings.append(f"{code}: heading listed twice")
            current = {"title": heading.group(2).strip(), "notes": None, "rows": []}
            modules[code] = current
            continue
        if current is None:
            continue
        if line.startswith("Notes:"):
            current["notes"] = line[len("Notes:"):].strip()
            continue
        if not line.startswith("|"):
            continue
        c = cells(line)
        if c[0] == "Action":
            if c[1:] != ROLES:
                warnings.append(f"{code}: the header columns are not the 15 roles in order")
            continue
        if set("".join(c)) <= {"-", " "}:
            continue
        if len(c) != 16:
            warnings.append(f"{code}: row with {len(c)} cells [{c[0][:60]}]")
            continue
        action, letters = c[0], c[1:]
        for role, letter in zip(ROLES, letters):
            if not LETTER.match(letter):
                warnings.append(f"{code} [{action[:50]}] {role}: unknown letter [{letter}]")
        if letters[ROLES.index("DEP")] != "-":
            warnings.append(f"{code} [{action[:50]}]: the dependant has no login, its cell must be '-'")
        if any(r["action"] == action for r in current["rows"]):
            warnings.append(f"{code} [{action[:50]}]: listed twice")
        current["rows"].append({"action": action, "letters": dict(zip(ROLES, letters))})

    if list(modules) != MODULES:
        warnings.append(f"expected modules M01 to M16 in order, found {list(modules)}")
    for code, module in modules.items():
        if not module["rows"]:
            warnings.append(f"{code}: no rows")
        starred = any(letter.endswith("*") for row in module["rows"] for letter in row["letters"].values())
        if starred and module["notes"] is None:
            warnings.append(f"{code}: a cell carries * but the table has no Notes line")

    for w in warnings:
        print("WARNING", w, file=sys.stderr)
    if warnings:
        return 1

    result = {"roles": ROLES, "modules": modules}
    # indent=4 matches the repo formatter (vp fmt), so scripts/check.ps1 stays green after a regenerate.
    text = json.dumps(result, indent=4, ensure_ascii=False) + "\n"
    summary = f"{len(modules)} modules, {sum(len(m['rows']) for m in modules.values())} spec rows"
    if check:
        if not OUT.exists() or OUT.read_text(encoding="utf-8") != text:
            print(f"{OUT.relative_to(ROOT)} differs from spec/03: run python scripts/spec-permissions.py", file=sys.stderr)
            return 1
        print(f"{summary}: {OUT.relative_to(ROOT)} matches spec/03")
        return 0
    OUT.parent.mkdir(parents=True, exist_ok=True)
    # newline="\n": on Windows, text mode would write CRLF.
    with OUT.open("w", encoding="utf-8", newline="\n") as fh:
        fh.write(text)
    print(f"{summary} -> {OUT.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main("--check" in sys.argv[1:]))
