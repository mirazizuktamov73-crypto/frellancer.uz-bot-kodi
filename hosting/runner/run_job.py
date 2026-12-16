import json
import os
import re
import selectors
import subprocess
import tempfile
import time
import uuid
from pathlib import Path, PurePosixPath
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from zipfile import ZIP_DEFLATED, ZipFile, is_zipfile

ROOT = Path(__file__).resolve().parent
KINDS = {"web", "telegram", "python", "javascript", "api", "database", "android"}
APK_LIMIT = 35 * 1024**2
PART = re.compile(r"[A-Za-z0-9_-][A-Za-z0-9._-]{0,79}\Z")
SECRET = re.compile(r"-----BEGIN [A-Z ]*PRIVATE KEY-----|\b(?:sk-(?:proj-)?[\w-]{20,}|gh[pousr]_[a-zA-Z0-9]{20,}|github_pat_[\w]{20,}|\d{6,14}:[\w-]{30,})", re.I)


class TestFailure(Exception):
    pass


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Hosting:
    def __init__(self, env):
        self.url = env.get("NUQTA_RUNNER_URL", "")
        url = urlsplit(self.url)
        task, nonce, run = (env.get(k, "") for k in ("NUQTA_TASK", "NUQTA_NONCE", "GITHUB_RUN_ID"))
        key = env.get("NUQTA_RUNNER_KEY", "")
        if (url.scheme != "https" or not url.hostname or url.username or url.password or url.query or url.fragment
                or not url.path.endswith("/index.php") or not re.fullmatch(r"[0-9]{1,12}", task)
                or not re.fullmatch(r"[a-f0-9]{40}", nonce) or not run.isdecimal() or len(key) < 48):
            raise ValueError("Invalid runner inputs or configuration")
        self.headers = {"X-Nuqta-Runner": key, "X-Nuqta-Task": task, "X-Nuqta-Nonce": nonce, "X-Nuqta-Run": run}
        self.opener = build_opener(NoRedirect())

    def call(self, action, payload=b"", kind="application/json", length=None):
        headers = dict(self.headers, **{"Content-Type": kind, "Content-Length": str(len(payload) if length is None else length)})
        req = Request(self.url + "?" + urlencode({"r": "runner-" + action}), payload, headers, method="POST")
        with self.opener.open(req, timeout=120) as response:
            body = response.read(1_500_001)
        if len(body) > 1_500_000:
            raise ValueError("Hosting response exceeded limit")
        return json.loads(body)


def materialize(work, items):
    if not isinstance(items, list) or not 2 <= len(items) <= 80:
        raise ValueError("Invalid file count")
    seen = set()
    total = 0
    names = []
    for item in items:
        name, content = item["path"], item["content"]
        parts = name.split("/")
        if (len(parts) > 12 or any(not PART.fullmatch(p) or p.endswith(".") for p in parts)
                or any(re.fullmatch(r"con|prn|aux|nul|com[1-9]|lpt[1-9]", p.split(".")[0], re.I) for p in parts)
                or any(p.casefold() in {"nuqta-ci", "app-debug.apk", "test-log.txt", "secrets", "credentials"} for p in parts)
                or SECRET.search(content) or "\0" in content):
            raise ValueError("Unsafe manifest file")
        folded = name.casefold()
        if folded in seen or any(s.startswith(folded + "/") or folded.startswith(s + "/") for s in seen):
            raise ValueError("Colliding manifest path")
        raw = content.encode("utf-8")
        total += len(raw)
        if total > 450000 or len(raw) > 180000:
            raise ValueError("Source limit exceeded")
        seen.add(folded)
        target = work.joinpath(*PurePosixPath(name).parts)
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(raw)
        names.append(name)
    if "README.md" not in names:
        raise ValueError("Missing README.md")
    return names


def read_test(process, apk, timeout):
    watch = selectors.DefaultSelector()
    watch.register(process.stdout, selectors.EVENT_READ, apk is not None)
    watch.register(process.stderr, selectors.EVENT_READ, False)
    deadline = time.monotonic() + timeout
    count = 0
    output = bytearray()
    with apk.open("wb") if apk else open(os.devnull, "wb") as binary:
        while watch.get_map():
            left = deadline - time.monotonic()
            if left <= 0:
                raise TestFailure("Tests timed out")
            for key, _ in watch.select(min(left, 0.5)):
                chunk = os.read(key.fd, 65536)
                if not chunk:
                    watch.unregister(key.fileobj)
                elif key.data:
                    count += len(chunk)
                    if count > APK_LIMIT:
                        raise TestFailure("APK exceeded size limit")
                    binary.write(chunk)
                else:
                    output.extend(chunk)
                    del output[:-7000]
    code = process.wait(timeout=max(1, int(deadline - time.monotonic())))
    message = SECRET.sub("[REDACTED]", output.decode(errors="replace")).strip()
    if code == 125:
        raise RuntimeError("Docker isolation setup failed")
    if code != 0:
        raise TestFailure(f"Exit code {code}\n{message[-5900:]}")
    return message[-6900:] or "Isolated tests passed."


def sandbox(src, kind, apk):
    image, name = "nuqta-trusted-runner:local", "nuqta-" + uuid.uuid4().hex
    env = {"PATH": os.environ["PATH"], "HOME": os.environ["HOME"]}
    runnerfile = "AndroidRunnerfile" if apk else "Runnerfile"
    subprocess.run(["docker", "build", "-f", str(ROOT / runnerfile), "-t", image, str(ROOT)], cwd=ROOT,
                   env=env, timeout=1300, check=True, stdout=subprocess.DEVNULL)
    args = ["docker", "run", "--rm", "--name", name, "--network=none", "--read-only", "--cap-drop=ALL",
            "--security-opt=no-new-privileges", "--pids-limit=160", "--user=1001:1001", "--log-driver=none",
            "--cpus=2" if apk else "--cpus=1", "--memory=2048m" if apk else "--memory=384m",
            "--tmpfs", "/tmp:rw,nosuid,nodev,exec,size=1200m,mode=1777" if apk else
            "/tmp:rw,nosuid,nodev,noexec,size=96m,mode=1777",
            "--volume", f"{src}:/input:ro", image, kind]
    process = subprocess.Popen(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env)
    try:
        result = read_test(process, apk, 720 if apk else 120)
    finally:
        if process.poll() is None:
            process.kill()
        process.wait(timeout=10)
        subprocess.run(["docker", "rm", "-f", name], env=env, timeout=20, check=False,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    if apk:
        if not is_zipfile(apk):
            raise TestFailure("Runner did not produce an APK")
        with ZipFile(apk) as compiled:
            if not {"AndroidManifest.xml", "classes.dex"} <= set(compiled.namelist()):
                raise TestFailure("Invalid APK contents")
    return result


def package(bundle, src, names, log, apk=None):
    with ZipFile(bundle, "w", ZIP_DEFLATED) as output:
        for name in names:
            output.write(src / name, name)
        output.writestr("test-log.txt", log)
        if apk:
            output.write(apk, "app-debug.apk")


def main():
    host = Hosting(os.environ)
    reply = host.call("take")
    kind = reply["kind"]
    try:
        if kind not in KINDS or (kind == "android" and os.environ.get("NUQTA_ANDROID_ENABLED") != "yes"):
            raise ValueError("Runner kind or Android setup is unavailable")
        with tempfile.TemporaryDirectory() as tmp:
            work = Path(tmp)
            src = work / "source"
            src.mkdir()
            names = materialize(src, reply["files"])
            apk = work / "app-debug.apk" if kind == "android" else None
            log = sandbox(src, kind, apk)
            bundle = work / "bundle.zip"
            package(bundle, src, names, log, apk)
            with bundle.open("rb") as file:
                host.call("finish", file, "application/zip", bundle.stat().st_size)
    except TestFailure as error:
        host.call("fail", json.dumps({"log": str(error), "repair": True}).encode())
        raise SystemExit("Isolated tests failed; inspect NUQTA dashboard")
    except HTTPError as error:
        raise SystemExit(f"Hosting endpoint returned HTTP {error.code}")
    except Exception as error:
        host.call("fail", json.dumps({"log": "Runner infrastructure error: " + type(error).__name__, "repair": False}).encode())
        raise SystemExit("Runner infrastructure failed; inspect the trusted workflow logs")
    print("Secure result upload completed")


if __name__ == "__main__":
    main()
