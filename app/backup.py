import json
import shutil
import sqlite3
import tempfile
from pathlib import Path

from .artifacts import archive_path
from .config import Settings
from .store import day


def snapshot(data, target, keep=3, disk_floor=512 * 1024**2):
    target.mkdir(parents=True, exist_ok=True, mode=0o700)
    suffix = day()
    final = target / f"snapshot-{suffix}"
    if final.exists():
        return final
    with tempfile.TemporaryDirectory(dir=target, prefix="partial-") as directory:
        staging = Path(directory) / "snapshot"
        staging.mkdir()
        archive_dir = staging / "artifacts"
        archive_dir.mkdir()
        db = staging / "nuqta.sqlite3"
        source_path = data / "nuqta.sqlite3"
        if not source_path.is_file():
            raise FileNotFoundError(source_path)
        source, dest = sqlite3.connect(source_path), sqlite3.connect(db)
        try:
            source.backup(dest)
            if dest.execute("PRAGMA integrity_check").fetchone()[0] != "ok":
                raise RuntimeError("SQLite backup integrity check failed")
            refs = dict(dest.execute("SELECT archive,digest FROM projects WHERE archive IS NOT NULL"))
            for (raw,) in dest.execute("SELECT payload FROM approvals WHERE status IN ('pending','approved')"):
                approval = json.loads(raw)
                if approval.get("archive"):
                    refs[approval["archive"]] = approval["digest"]
        finally:
            source.close()
            dest.close()
        for name, digest in refs.items():
            src = archive_path(data, name, digest)
            if shutil.disk_usage(target).free < disk_floor + src.stat().st_size:
                raise RuntimeError("Free disk space is too low for backup")
            shutil.copy2(src, archive_dir / name)
        staging.replace(final)
    for outdated in sorted(target.glob("snapshot-????-??-??"), reverse=True)[keep:]:
        if outdated.is_dir() and not outdated.is_symlink():
            shutil.rmtree(outdated)
    return final


if __name__ == "__main__":
    cfg = Settings()
    print(snapshot(cfg.data, cfg.data.parent / "backups"))
