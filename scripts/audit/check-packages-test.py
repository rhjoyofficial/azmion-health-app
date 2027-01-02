"""The rules of check-packages.py, without the net: python scripts/audit/check-packages-test.py"""

import importlib.util
import json
import unittest
from datetime import date
from pathlib import Path

spec = importlib.util.spec_from_file_location("check_packages", Path(__file__).parent.parent / "check-packages.py")
check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check)

TODAY = date(2027, 1, 2)

# As the three tools answered on 2 January 2027, shortened.
COMPOSER = {"advisories": {"egulias/email-validator": [{
    "advisoryId": "PKSA-q5t3-8g8c-p7t9", "packageName": "egulias/email-validator", "title": "SMTP command injection", "cve": None,
    "link": "https://github.com/egulias/EmailValidator/security/advisories/GHSA-gqww-hx7q-rvqm",
    "sources": [{"name": "GitHubRepository", "remoteId": "GHSA-gqww-hx7q-rvqm"}], "severity": "high"}]}, "abandoned": []}
PNPM = {"advisories": {"1255086": {
    "id": 1255086, "title": "Vite+: code of a repository runs", "module_name": "vite-plus", "severity": "high",
    "github_advisory_id": "GHSA-w3fr-4c3g-xhw3", "url": "https://github.com/advisories/GHSA-w3fr-4c3g-xhw3"}}, "metadata": {}}
PIP = {"dependencies": [
    {"name": "idna", "version": "3.22", "vulns": []},
    {"name": "h11", "version": "0.14.0", "vulns": [{"id": "PYSEC-2025-1", "aliases": ["CVE-2025-43859", "GHSA-vqfr-h8mv-ghfj"], "fix_versions": ["0.16.0"], "description": "x"}]}]}


def notice(severity, package="ws", ids=("GHSA-rx28-c24h-x234",)):
    return check.Notice("pnpm", package, frozenset(ids), severity, "a hole", "https://example.com")


def exception(**other):
    return {"id": "GHSA-rx28-c24h-x234", "package": "ws", "reason": "only in the tests, never on a server", "until": "2027-02-01", **other}


class Reading(unittest.TestCase):
    def test_each_tool_is_read(self):
        for read, answer, package, known in (
            (check.read_composer, COMPOSER, "egulias/email-validator", "GHSA-gqww-hx7q-rvqm"),
            (check.read_pnpm, PNPM, "vite-plus", "GHSA-w3fr-4c3g-xhw3"),
            (check.read_pip, PIP, "h11", "CVE-2025-43859"),
        ):
            with self.subTest(package):
                [found] = read(answer)
                self.assertEqual(found.package, package)
                self.assertIn(known, found.ids)
        self.assertEqual(check.read_composer(COMPOSER)[0].severity, "high")
        self.assertEqual(check.read_pnpm(PNPM)[0].severity, "high")

    def test_an_answer_without_notices_is_clean(self):
        self.assertEqual(check.read_composer({"advisories": [], "abandoned": []}), [])
        self.assertEqual(check.read_pnpm({"advisories": {}, "metadata": {}}), [])
        self.assertEqual(check.read_pip({"dependencies": [{"name": "idna", "version": "3.22", "vulns": []}]}), [])

    def test_an_answer_that_says_nothing_is_never_clean(self):
        for read, answer in (
            (check.read_composer, {}), (check.read_pnpm, {"error": {"code": "ERR_PNPM_AUDIT_BAD_RESPONSE"}}), (check.read_pip, {}),
            (check.read_pip, {"dependencies": []}), (check.read_pip, {"dependencies": [{"name": "h11", "skip_reason": "not found"}]}),
        ):
            with self.subTest(answer), self.assertRaises(check.NotAsked):
                read(answer)


class Judging(unittest.TestCase):
    def red(self, notices, exceptions=()):
        return check.judge(notices, list(exceptions), TODAY)[0]

    def test_high_and_critical_are_red(self):
        for severity in ("high", "critical", "HIGH"):
            self.assertEqual(len(self.red([notice(severity)])), 1, severity)

    def test_a_notice_without_a_known_weight_is_red(self):
        for severity in (None, "", "new word"):
            self.assertEqual(len(self.red([notice(severity)])), 1, severity)

    def test_less_than_high_is_said_and_not_red(self):
        for severity in ("medium", "moderate", "low", "info"):
            red, said = check.judge([notice(severity)], [], TODAY)
            self.assertEqual(red, [], severity)
            self.assertIn("ws", said[0])

    def test_an_exception_holds_up_to_its_last_day(self):
        self.assertEqual(self.red([notice("high")], [exception()]), [])
        self.assertEqual(self.red([notice("high")], [exception(until="2027-01-02")]), [])

    def test_an_exception_past_its_date_is_red_even_without_the_hole(self):
        self.assertEqual(len(self.red([notice("high")], [exception(until="2027-01-01")])), 2)
        self.assertEqual(len(self.red([], [exception(until="2027-01-01")])), 1)

    def test_an_exception_is_for_one_hole_of_one_package(self):
        self.assertEqual(len(self.red([notice("high", package="vite-plus")], [exception()])), 1)
        self.assertEqual(len(self.red([notice("high", ids=("GHSA-other",))], [exception()])), 1)

    def test_an_exception_needs_a_reason_and_a_date(self):
        for broken in ({"reason": " "}, {"until": "soon"}, {"until": None}, {"id": ""}, {"package": ""}):
            self.assertEqual(len(self.red([notice("high")], [exception(**broken)])), 2, broken)
        self.assertEqual(len(self.red([], ["GHSA-rx28-c24h-x234"])), 1)

    def test_an_exception_nobody_needs_is_named(self):
        red, said = check.judge([], [exception()], TODAY)
        self.assertEqual(red, [])
        self.assertIn("GHSA-rx28-c24h-x234", said[0])

    def test_the_file_of_the_exceptions_can_be_read(self):
        self.assertIsInstance(json.loads(check.EXCEPTIONS.read_text(encoding="utf-8")), list)


if __name__ == "__main__":
    unittest.main()
