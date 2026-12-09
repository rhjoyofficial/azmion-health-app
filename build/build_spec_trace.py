"""Builds the 'Requirements covered' table for sdlc/0001-health-app-build/spec.md and checks it.
Every FR id in requirements.md must map to at least one spec part; every FR with UI must have a screen
or be listed as server-only. Rerun after any spec change:
    python build/build_spec_trace.py
Writes spec/_trace.md (included into spec.md between the TRACE markers) and prints the counts.
"""
import re
from pathlib import Path

ROOT = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03")
SD = ROOT / "sdlc" / "0001-health-app-build"
REQ = (SD / "requirements.md").read_text(encoding="utf-8")
SPEC = SD / "spec"
MASTER = SD / "spec.md"

FR_RE = re.compile(r"FR-[A-Z]{2,4}-\d{2}")
rows = re.findall(r"^\| (FR-[A-Z]{2,4}-\d{2}) \| (.+?) \|", REQ, flags=re.M)
frs = {fid: title for fid, title in rows}

PARTS = {
    "01": "01-architecture.md", "02": "02-data-model.md", "03": "03-permissions-security.md",
    "04": "04-flows.md", "05": "05-api.md", "06": "06-screens.md", "07": "07-ai.md", "08": "08-settings-rules.md",
}
texts = {k: (SPEC / v).read_text(encoding="utf-8") for k, v in PARTS.items()}

# screens: rows "| PA-01 | name | FR-..., FR-... |"
screens = {f: [] for f in frs}
for m in re.finditer(r"^\| ((?:PA|DA|WB|DC|AD|DOC)-\d{2,3}) \| [^|]+\| ([^|]+)\|", texts["06"], flags=re.M):
    for f in FR_RE.findall(m.group(2)):
        if f in screens and m.group(1) not in screens[f]:
            screens[f].append(m.group(1))

# flows: "## FL-01 title" blocks
flows = {f: [] for f in frs}
# Only the flow blocks count. The "Flow to FR table" index at the end is cut off first,
# so it is not read as part of the last flow (fixed 6 Dec 2026).
flow_body, _, flow_index = texts["04"].partition("## Flow to FR table")
for block in re.split(r"^## (?=FL-\d{2})", flow_body, flags=re.M)[1:]:
    fl = block[:5]
    for f in set(FR_RE.findall(block)):
        if f in flows and fl not in flows[f]:
            flows[f].append(fl)
# FRs the index names as "Not in any flow, by design" are server only for flows
flow_server_only = set()
for line in flow_index.splitlines():
    if line.startswith("Not in any flow"):
        flow_server_only.update(f for f in FR_RE.findall(line) if f in flows and not flows[f])

# server-only FRs: named in the 06 coverage section as having no screen
cov = texts["06"].split("## 7.", 1)[1].split("## 8.", 1)[0] if "## 7." in texts["06"] else ""
server_only = set()
for line in cov.splitlines():
    if re.search(r"server|no screen|background|job", line, flags=re.I):
        for f in FR_RE.findall(line):
            if not screens.get(f):
                server_only.add(f)

parts = {f: [k for k, t in texts.items() if f in t] for f in frs}

missing_part = [f for f in frs if not parts[f]]
missing_screen = [f for f in frs if not screens[f] and f not in server_only]
missing_flow = [f for f in frs if not flows[f] and f not in flow_server_only]
missing_api = [f for f in frs if "05" not in parts[f]]
missing_data = [f for f in frs if "02" not in parts[f]]


def short(s, n=70):
    s = s.strip()
    return s if len(s) <= n else s[: n - 1].rstrip() + "..."


def ids(lst, n=6):
    return ", ".join(lst[:n]) + (f" +{len(lst) - n}" if len(lst) > n else "")


out = ["| FR | Requirement (short) | Spec parts | Screens | Flows |", "|---|---|---|---|---|"]
for f, title in frs.items():
    scr = ids(screens[f]) if screens[f] else ("server only" if f in server_only else "MISSING")
    flw = ids(flows[f], 4) or ("server only" if f in flow_server_only else "none")
    out.append(f"| {f} | {short(title)} | {' '.join(parts[f]) or 'MISSING'} | {scr} | {flw} |")
summary = (
    f"Counts (script `build/build_spec_trace.py`): {len(frs)} FR; in a spec part {len(frs) - len(missing_part)}/{len(frs)}; "
    f"with a screen {len(frs) - len(missing_screen) - len(server_only)} + server only {len(server_only)} = "
    f"{len(frs) - len(missing_screen)}/{len(frs)}; in a flow {len(frs) - len(missing_flow) - len(flow_server_only)} + server only "
    f"{len(flow_server_only)} = {len(frs) - len(missing_flow)}/{len(frs)}; "
    f"in the API {len(frs) - len(missing_api)}/{len(frs)}; in the data model {len(frs) - len(missing_data)}/{len(frs)}."
)
(SPEC / "_trace.md").write_text(summary + "\n\n" + "\n".join(out) + "\n", encoding="utf-8")

if MASTER.exists():
    m = MASTER.read_text(encoding="utf-8")
    block = "<!-- TRACE START -->\n" + summary + "\n\n" + "\n".join(out) + "\n<!-- TRACE END -->"
    m2 = re.sub(r"<!-- TRACE START -->.*?<!-- TRACE END -->", lambda _: block, m, flags=re.S)
    MASTER.write_text(m2, encoding="utf-8")

print(summary)
print("missing part:", missing_part)
print("missing screen (not server only):", missing_screen)
print("server only:", sorted(server_only))
print("missing flow:", missing_flow)
print("missing api:", missing_api)
print("missing data:", missing_data)
