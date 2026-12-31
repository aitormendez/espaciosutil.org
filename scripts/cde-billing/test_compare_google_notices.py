import json
import tempfile
import unittest
from pathlib import Path

from compare_google_notices import compare


class CompareNotices(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.a, self.b = (Path(folder.name) / p for p in ("a", "b"))
        self.entry = dict(environment="sandbox", utc=100, fingerprint="a" * 64, result="persisted")
        self.ignored = dict(self.entry, environment="production", result="other_environment", utc=101)
        self.write(self.a, self.entry)
        self.write(self.b, self.ignored)

    def write(self, path, *rows):
        path.write_text("".join(json.dumps(row) + "\n" for row in rows), encoding="utf-8")
        path.chmod(0o600)

    def test_duplicates_and_other_direction(self):
        self.write(self.a, self.entry, self.entry, dict(self.entry, result="other_environment", fingerprint="b"*64))
        self.write(self.b, self.ignored, self.ignored, dict(self.ignored, result="persisted", fingerprint="b"*64))
        self.assertEqual(compare(self.a, self.b, 99, 102), (1, 0))

    def test_unmatched_and_old(self):
        self.assertEqual(compare(self.a, self.b, 99, 100), (0, 1))
        self.assertEqual(compare(self.a, self.b, 102, 120), (0, 0))
        self.write(self.a, self.entry, dict(self.entry, fingerprint="c"*64))
        self.assertEqual(compare(self.a, self.b, 99, 110), (1, 1))

    def test_both_persisted_or_conflicting(self):
        conflict = dict(self.ignored, result="persisted")
        for rows in [(conflict,), (conflict, self.ignored)]:
            self.write(self.b, *rows)
            with self.assertRaises(ValueError):
                compare(self.a, self.b, 99, 105)

    def test_invalid_export(self):
        for bad in [dict(self.ignored, email="unwanted"), self.entry, dict(self.ignored, fingerprint="")]:
            self.write(self.b, bad)
            with self.assertRaises(ValueError):
                compare(self.a, self.b, 99, 105)
        self.write(self.b, self.ignored)
        self.b.chmod(0o644)
        with self.assertRaises(ValueError):
            compare(self.a, self.b, 99, 105)
