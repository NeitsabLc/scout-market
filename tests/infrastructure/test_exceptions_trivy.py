#!/usr/bin/env python3
"""Every Trivy exception must be justified, dated and still in force."""
from datetime import date, datetime, timezone
from pathlib import Path
import re
import unittest

IGNORE_FILE = Path(__file__).resolve().parents[2] / ".trivyignore.yaml"


def read_entries(text):
    """Parse the flat subset of YAML used by the file; reject anything else."""
    entries = []
    for line in text.splitlines():
        line = line.rstrip()
        if not line or line.lstrip().startswith("#") or re.fullmatch(r"[a-z]+:( \[\])?", line):
            continue
        start = re.fullmatch(r"  - id: (\S+)", line)
        field = re.fullmatch(r"    ([a-z_]+): (.+)", line)
        if start:
            entries.append({"id": start[1]})
        elif field and entries:
            entries[-1][field[1]] = field[2]
        else:
            raise ValueError(f"unsupported line: {line!r}")
    return entries


def problems(entry, today):
    found = []
    if not entry.get("statement", "").strip(" '\""):
        found.append("statement missing")
    value = entry.get("expired_at", "")
    try:
        if not re.fullmatch(r"\d{4}-\d{2}-\d{2}", value):
            raise ValueError
        # Trivy stops applying an exception from the start of that day.
        if date.fromisoformat(value) <= today:
            found.append("expired")
    except ValueError:
        found.append("expired_at is not a date")
    return found


class ExceptionsTrivyTest(unittest.TestCase):
    def test_exceptions_are_justified_and_in_force(self):
        today = datetime.now(timezone.utc).date()
        for entry in read_entries(IGNORE_FILE.read_text()):
            with self.subTest(id=entry["id"]):
                self.assertEqual(problems(entry, today), [])

    def test_invalid_entries_are_detected(self):
        today = date(2030, 1, 2)
        valid = {"id": "X", "statement": "reason", "expired_at": "2030-01-03"}
        self.assertEqual(problems(valid, today), [])
        self.assertEqual(problems(dict(valid, expired_at="2030-01-02"), today), ["expired"])
        self.assertEqual(problems(dict(valid, expired_at="2030-13-01"), today), ["expired_at is not a date"])
        self.assertEqual(problems({"id": "X"}, today), ["statement missing", "expired_at is not a date"])


if __name__ == "__main__":
    unittest.main()
