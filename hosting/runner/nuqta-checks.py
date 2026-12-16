import compileall
import sqlite3
import sys
import unittest
from pathlib import Path

root = Path.cwd()
if not compileall.compile_dir(root, quiet=1, force=True):
    raise SystemExit(1)

if sys.argv[1] == "database":
    with sqlite3.connect(":memory:") as conn:
        conn.executescript((root / "schema.sql").read_text(encoding="utf-8"))
        if not conn.execute("SELECT 1 FROM sqlite_schema WHERE type='table'").fetchone():
            raise SystemExit("No schema tables were created")

sys.path.insert(0, str(root))
tests = unittest.defaultTestLoader.discover(str(root))
if (root / "tests").is_dir() and tests.countTestCases() == 0:
    tests = unittest.defaultTestLoader.discover(str(root / "tests"))
if not tests.countTestCases():
    raise SystemExit("No unittest cases were discovered")
raise SystemExit(not unittest.TextTestRunner(verbosity=2).run(tests).wasSuccessful())
