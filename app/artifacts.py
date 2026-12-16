import asyncio
import hashlib
import os
import re
import shutil
import sys
import tempfile
import uuid
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

from .store import Problem

COMPONENT = re.compile(r"[A-Za-z0-9_-][A-Za-z0-9._-]{0,79}\Z")
ARCHIVE = re.compile(r"project-\d+-\d+\.zip\Z")
SECRET = re.compile(r"(?i)(-----BEGIN [A-Z ]*PRIVATE KEY-----|\b(?:sk-(?:proj-)?[A-Za-z0-9_-]{20,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|\d{6,14}:[A-Za-z0-9_-]{30,}))")
RESERVED = {"con", "prn", "aux", "nul", *(f"com{i}" for i in range(1, 10)), *(f"lpt{i}" for i in range(1, 10))}
DENIED = {"nuqta-ci", "nuqta-ci.yml", "test-log.txt", "app-debug.apk", "credentials", "secrets"}
APK_LIMIT = 35 * 1024**2
OPS = Path(__file__).resolve().parent.parent / "ops"


def validate(manifest):
    if not 2 <= len(manifest.files) <= 80:
        raise Problem("Fayllar soni chegaradan tashqarida.")
    files = {}
    folded = set()
    for f in manifest.files:
        parts = f.path.split("/")
        if (len(parts) > 12 or any(not COMPONENT.fullmatch(p) or p.endswith(".") or
                                  p.lower().split(".")[0] in RESERVED or p.casefold() in DENIED
                                  for p in parts)):
            raise Problem("Generatsiya qilingan fayl yo‘li yaroqsiz.")
        key = f.path.casefold()
        if (key in folded or any(key.startswith(old + "/") or old.startswith(key + "/") for old in folded)
                or len(f.content.encode()) > 180_000 or SECRET.search(f.content) or "\x00" in f.content):
            raise Problem("Fayl to‘qnashuvi, hajm chegarasi yoki maxfiy kalitga mos matn aniqlandi.")
        folded.add(key)
        files[f.path] = f.content
    if not files.get("README.md", "").strip():
        raise Problem("README.md talab qilinadi.")
    return files


def checksum(path):
    with path.open("rb") as file:
        return hashlib.file_digest(file, "sha256").hexdigest()


def archive_path(data, name, digest):
    if not name or not ARCHIVE.fullmatch(name):
        raise Problem("Tayyor ZIP mavjud emas.")
    path = data / "artifacts" / name
    if not path.is_file() or path.is_symlink() or checksum(path) != digest:
        raise Problem("ZIP topilmadi yoki nazorat summasi o‘zgargan.")
    return path


async def drain(stream, *, limit, output=None):
    tail = bytearray()
    size = 0
    while chunk := await stream.read(65536):
        size += len(chunk)
        if output:
            if size > limit:
                raise Problem("APK hajmi chegaradan oshdi.")
            output.write(chunk)
        else:
            tail.extend(chunk)
            del tail[:-limit]
    return tail.decode(errors="replace")


def runner_environment():
    return {key: os.environ[key] for key in
            ("PATH", "HOME", "XDG_RUNTIME_DIR", "XDG_CONFIG_HOME", "XDG_DATA_HOME", "DBUS_SESSION_BUS_ADDRESS")
            if key in os.environ}


async def verify_runner(cfg, kind):
    image = cfg.android_image if kind == "android" else cfg.runner_image
    if not image:
        raise Problem("Android runner tasviri sozlanmagan.")
    if shutil.disk_usage(cfg.data).free < cfg.disk_floor:
        raise Problem("Diskda ishga tushirish uchun joy yetarli emas.")
    if sys.platform != "linux" or not shutil.which(cfg.runner):
        raise Problem("Build uchun Ubuntu/Linux va rootless Podman kerak.")
    checks = [
        (["info", "--format", "{{.Host.Security.Rootless}} {{.Host.CgroupsVersion}}"], b"true v2"),
        (["image", "exists", image], None),
    ]
    for arguments, expected in checks:
        proc = await asyncio.create_subprocess_exec(
            cfg.runner, *arguments, env=runner_environment(),
            stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
        try:
            stdout, _ = await asyncio.wait_for(proc.communicate(), 15)
        except (TimeoutError, asyncio.CancelledError):
            if proc.returncode is None:
                proc.kill()
                await proc.communicate()
            raise
        if proc.returncode != 0 or (expected is not None and stdout.strip() != expected):
            raise Problem("Rootless Podman, cgroup v2 yoki mahalliy runner tasviri mavjud emas.")


async def sandbox(cfg, source, kind, apk):
    image = cfg.android_image if kind == "android" else cfg.runner_image
    memory = cfg.android_memory if kind == "android" else cfg.runner_memory
    name = "nuqta-" + uuid.uuid4().hex
    cmd = [cfg.runner, "run", "--rm", "--name", name, "--pull=never", "--network=none", "--http-proxy=false",
           "--read-only", "--read-only-tmpfs=false", "--cap-drop=all", "--security-opt=no-new-privileges",
           "--userns=keep-id", "--pids-limit=160", f"--memory={memory}m",
           f"--memory-swap={memory}m", "--cpus=1", "--log-driver=none",
           "--tmpfs", "/tmp:rw,nosuid,nodev,mode=1777," +
           ("exec,size=1200m" if apk else "noexec,size=96m"),
           "--volume", f"{source}:/input:ro", image, kind]
    runner_env = runner_environment()
    try:
        proc = await asyncio.create_subprocess_exec(
            *cmd, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE, env=runner_env)
    except FileNotFoundError:
        raise Problem("Rootless Podman ishga tushirish buyrug‘i topilmadi.") from None
    tasks = []
    try:
        with apk.open("wb") if apk else open(os.devnull, "wb") as sink:
            tasks = [asyncio.create_task(drain(proc.stdout, limit=APK_LIMIT if apk else 6000,
                                                output=sink if apk else None)),
                     asyncio.create_task(drain(proc.stderr, limit=6000)),
                     asyncio.create_task(proc.wait())]
            stdout, stderr, code = await asyncio.wait_for(asyncio.gather(*tasks), 720 if apk else 100)
        log = SECRET.sub("[REDACTED]", (stdout + "\n" + stderr).strip())[-6000:]
        if code in {125, 126, 127}:
            raise Problem(f"Podman yoki runner sozlanmagan (exit {code}). {log[-320:]}")
        if code != 0:
            return False, f"Exit {code}\n{log}"
        if apk:
            if apk.stat().st_size == 0:
                return False, "APK stdout orqali olinmadi."
            import zipfile
            if not zipfile.is_zipfile(apk):
                return False, "APK ZIP formati yaroqsiz."
            with zipfile.ZipFile(apk) as built:
                if not {"AndroidManifest.xml", "classes.dex"} <= set(built.namelist()):
                    return False, "APK tarkibi yaroqsiz."
        return True, log
    except TimeoutError:
        return False, "Sandbox execution timed out."
    finally:
        for task in tasks:
            if not task.done():
                task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
        if proc.returncode is None:
            proc.kill()
            await proc.communicate()
        cleanup = await asyncio.create_subprocess_exec(
            cfg.runner, "rm", "-f", name, stdout=asyncio.subprocess.DEVNULL,
            stderr=asyncio.subprocess.DEVNULL, env=runner_env)
        try:
            await asyncio.wait_for(cleanup.wait(), 15)
        except TimeoutError:
            cleanup.kill()
            await cleanup.wait()


async def build(cfg, store, ai, task, project):
    await verify_runner(cfg, project["kind"])
    output = cfg.data / "artifacts"
    output.mkdir(mode=0o700, exist_ok=True)
    manifest = None
    detail = None
    with tempfile.TemporaryDirectory(dir=cfg.data, prefix="build-") as tmp:
        work = Path(tmp)
        apk = work / "app-debug.apk" if project["kind"] == "android" else None
        for step in range(3):
            store.progress(task["id"], f"Codex generation {step + 1}/3")
            manifest = await ai.generate(project, manifest, detail)
            try:
                files = validate(manifest)
            except Problem as exc:
                detail = str(exc)
                manifest = None
                continue
            source = work / f"source-{step}"
            for name, body in files.items():
                path = source / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text(body, encoding="utf-8", newline="\n")
            store.progress(task["id"], f"Isolated tests {step + 1}/3")
            passed, detail = await sandbox(cfg, source, project["kind"], apk)
            if passed:
                break
        else:
            raise Problem(f"Test yoki manba tekshiruvi o‘tmadi. {detail[-700:]}")
        name = f"project-{project['id']}-{task['id']}.zip"
        zip_tmp = work / name
        with ZipFile(zip_tmp, "w", ZIP_DEFLATED) as pack:
            for key in sorted(files):
                pack.write(source / key, key)
            pack.writestr("test-log.txt", detail)
            if not apk:
                workflow = (OPS / "project-ci.yml").read_text(encoding="utf-8")
                pack.writestr(".github/workflows/nuqta-ci.yml", workflow.replace("__KIND__", project["kind"]))
                for ci_file in ("Runnerfile", "nuqta-run.sh", "nuqta-checks.py"):
                    pack.write(OPS / ci_file, "nuqta-ci/" + ci_file)
            if apk:
                pack.write(apk, apk.name)
        zip_final = output / name
        zip_tmp.replace(zip_final)
        return {"state": "built", "archive": name, "digest": checksum(zip_final),
                "branch": None, "commit_sha": None}
