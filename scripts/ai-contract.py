"""Copy the contract of the AI service to the PHP tests (plan-WP-20 decision 3): they run in a container that sees apps/server only.

Usage (repo root):  python scripts/ai-contract.py           write apps/server/tests/Fixtures/AI/openapi.yaml
                    python scripts/ai-contract.py --check   fail when the two differ
"""

from __future__ import annotations

import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
CONTRACT = ROOT / "services/ai/openapi.yaml"
COPY = ROOT / "apps/server/tests/Fixtures/AI/openapi.yaml"


def main() -> int:
    contract = CONTRACT.read_bytes().replace(b"\r\n", b"\n")
    if "--check" not in sys.argv[1:]:
        COPY.parent.mkdir(parents=True, exist_ok=True)
        COPY.write_bytes(contract)
        print(f"written: {COPY.relative_to(ROOT).as_posix()}")
        return 0
    if COPY.is_file() and COPY.read_bytes().replace(b"\r\n", b"\n") == contract:
        print("OK: the PHP tests hold the contract of services/ai/openapi.yaml")
        return 0
    print("DIFFERENT: run python scripts/ai-contract.py", file=sys.stderr)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
