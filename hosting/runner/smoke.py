"""Use harmless fixtures to verify the same executor used for customer jobs."""
import hashlib
import shutil
import sys
import tempfile
from pathlib import Path
from zipfile import ZipFile

from run_job import ROOT, package, sandbox


def smoke(kind):
    out = ROOT / "smoke-output"
    out.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory() as temp:
        folder = Path(temp)
        source = folder / "source"
        apk = None
        if kind == "web":
            source.mkdir()
            (source / "index.html").write_text("<!doctype html><title>NUQTA</title><h1>Hello</h1>", encoding="utf-8")
            (source / "index.test.cjs").write_text(
                "const {test} = require('node:test');\n"
                "const {strictEqual} = require('node:assert');\n"
                "const {readFileSync} = require('node:fs');\n"
                "test('page heading', () => strictEqual(readFileSync('index.html','utf8').includes('<h1>Hello</h1>'), true));\n",
                encoding="utf-8",
            )
        elif kind == "android":
            shutil.copytree(ROOT / "android-cache", source)
            apk = folder / "app-debug.apk"
        else:
            raise ValueError("Unknown smoke target")
        (source / "README.md").write_text("# NUQTA isolated runner sample\n", encoding="utf-8")
        log = sandbox(source, kind, apk)
        names = sorted(p.relative_to(source).as_posix() for p in source.rglob("*") if p.is_file())
        bundle = out / f"nuqta-{kind}.zip"
        package(bundle, source, names, log, apk)
        with ZipFile(bundle) as result:
            if result.testzip() is not None:
                raise RuntimeError("ZIP CRC validation failed")
            if apk and "app-debug.apk" not in result.namelist():
                raise RuntimeError("APK missing from ZIP")
        if apk:
            shutil.copyfile(apk, out / "app-debug.apk")
        with bundle.open("rb") as file:
            digest = hashlib.file_digest(file, "sha256").hexdigest()
        print(f"{kind}: isolated tests passed, ZIP SHA-256 {digest}")


if __name__ == "__main__":
    smoke(sys.argv[1])
