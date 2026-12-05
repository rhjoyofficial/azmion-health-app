"""Traceability check for sdlc/0001-health-app-build/requirements.md.
Every feature F1-F144 and audit-added A1-A18 must appear in a Source column; also counts ids.
Run: python build/check_requirements_trace.py
"""
import re
from pathlib import Path

REQ = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03/sdlc/0001-health-app-build/requirements.md")
text = REQ.read_text(encoding="utf-8")

fs, as_ = set(), set()
ids = []
for line in text.splitlines():
    if not line.startswith("| "):
        continue
    cells = [c.strip() for c in line.strip().strip("|").split("|")]
    if re.match(r"(FR-[A-Z]+-\d+|BR-\d+)$", cells[0]):
        ids.append(cells[0])
        src = cells[3] if cells[0].startswith("FR-") else cells[2]
        fs |= {int(x) for x in re.findall(r"\bF(\d+)\b", src)}
        as_ |= {int(x) for x in re.findall(r"\bA(\d+)\b", src)}

missing_f = sorted(set(range(1, 145)) - fs)
missing_a = sorted(set(range(1, 19)) - as_)
dupes = sorted({i for i in ids if ids.count(i) > 1})
frs = [i for i in ids if i.startswith("FR-")]
result = (f"FR {len(frs)}, BR {len(ids) - len(frs)}, DR {len(re.findall(r'^\| DR-', text, flags=re.M))}, "
          f"NFR {len(re.findall(r'^\| NFR-', text, flags=re.M))}. "
          f"Features covered {144 - len(missing_f)} of 144 (missing {missing_f or 'none'}); "
          f"audit-added covered {18 - len(missing_a)} of 18 (missing {missing_a or 'none'}); "
          f"duplicate ids: {dupes or 'none'}.")
print(result)
if not missing_f and not missing_a and not dupes:
    marker = "Checked by script `build/check_requirements_trace.py`"
    new = re.sub(r"(Checked by script `build/check_requirements_trace.py`)[^\n]*",
                 marker + ": " + result, text)
    REQ.write_text(new, encoding="utf-8")
