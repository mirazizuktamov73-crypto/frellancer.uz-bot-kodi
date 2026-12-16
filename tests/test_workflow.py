import asyncio
import json
from types import SimpleNamespace
from zipfile import ZipFile

import httpx
import pytest

from app import main
from app.ai import Manifest
from app.artifacts import archive_path, build, checksum, validate
from app.backup import snapshot
from app.store import Problem, Store


ANALYSIS = {
    "requirements": ["Responsive page"], "questions": [], "risks": [],
    "estimate": {"hours_min": 2, "hours_max": 5, "uzs_min": 100000, "uzs_max": 350000, "assumptions": []},
    "proposal": {"uz": "Taklif", "ru": "Предложение", "en": "Proposal"},
    "response": {"uz": "Javob", "ru": "Ответ", "en": "Reply"},
}


@pytest.fixture
def store(tmp_path):
    return Store(tmp_path / "data")


def analyze(store):
    pid = store.add("Site", "Build a responsive web page", "web", "operator")
    store.queue(pid, "analyze", "operator")
    task = store.claim()
    store.finish(task, "done", "Ready", state="analyzed", analysis=json.dumps(ANALYSIS))
    return pid


def approve_proposal(store, pid):
    approval = store.request(pid, "proposal", "operator", language="ru")
    assert store.decide(approval, "operator", "approve") == "approved"
    return approval


def test_approval_emergency_stop_and_audit(store):
    pid = analyze(store)
    with pytest.raises(Problem):
        store.queue(pid, "build", "operator")
    approved = approve_proposal(store, pid)
    assert store.decide(approved, "operator", "complete") == "completed"
    with pytest.raises(Problem):
        store.decide(approved, "operator", "approve")

    payment = store.request(pid, "payment", "operator", note="100000 UZS to vendor")
    with pytest.raises(Problem):
        store.decide(payment, "operator", "complete")
    assert store.decide(payment, "operator", "approve") == "approved"

    store.queue(pid, "build", "operator")
    task = store.claim()
    store.pause("operator", True)
    with pytest.raises(Problem):
        store.decide(payment, "operator", "complete")
    assert store.claim() is None
    store.pause("operator", False)
    store.finish(task, "done", "late result", state="built")
    assert store.get(pid)["state"] == "approved"
    assert store.rows("SELECT status FROM tasks WHERE id=?", (task["id"],))[0]["status"] == "cancelled"
    assert store.decide(payment, "operator", "complete") == "completed"
    assert "payment_completed" in [r["event"] for r in store.rows("SELECT event FROM audit")]


def test_build_retry_integrity_backup_and_delivery(store, monkeypatch):
    pid = analyze(store)
    approve_proposal(store, pid)
    store.queue(pid, "build", "operator")
    task = store.claim()
    cfg = SimpleNamespace(data=store.db.parent)
    calls = []

    class Model:
        async def generate(self, project, earlier, error):
            calls.append((earlier, error))
            return Manifest.model_validate({"files": [
                {"path": "README.md", "content": "# Site"},
                {"path": "index.html", "content": "<!doctype html><title>Site</title>"},
            ]})

    async def runner(cfg, source, kind, apk):
        assert (source / "index.html").exists()
        return (len(calls) == 2, "test passed" if len(calls) == 2 else "test failed")

    async def preflight(cfg, kind):
        assert kind == "web"

    monkeypatch.setattr("app.artifacts.verify_runner", preflight)
    monkeypatch.setattr("app.artifacts.sandbox", runner)
    changes = asyncio.run(build(cfg, store, Model(), task, store.get(pid)))
    assert calls[1][1] == "test failed"
    store.finish(task, "done", "ZIP ready", **changes)
    path = archive_path(cfg.data, changes["archive"], changes["digest"])
    with ZipFile(path) as zip_file:
        assert ".github/workflows/nuqta-ci.yml" in zip_file.namelist()
        assert zip_file.read("test-log.txt") == b"test passed"
    backup = snapshot(cfg.data, cfg.data.parent / "backups", disk_floor=0)
    assert (backup / "nuqta.sqlite3").exists()
    assert checksum(backup / "artifacts" / path.name) == changes["digest"]

    aid = store.request(pid, "delivery", "operator", note="Client portal")
    with pytest.raises(Problem):
        store.decide(aid, "operator", "complete")
    store.decide(aid, "operator", "approve")
    assert store.get(pid)["state"] == "built"
    store.decide(aid, "operator", "complete")
    assert store.get(pid)["state"] == "delivered"
    path.write_bytes(b"corrupted")
    with pytest.raises(Problem, match="nazorat"):
        archive_path(cfg.data, path.name, changes["digest"])


@pytest.mark.parametrize("path", ["../x", "a/../x", ".git/config", "C:/x", "a\\b", "con.txt", "nuqta-ci/Runnerfile", "readme.MD"])
def test_manifest_blocks_unsafe_paths(path):
    m = Manifest.model_validate({"files": [{"path": "README.md", "content": "Description"},
                                           {"path": path, "content": "bad"}]})
    with pytest.raises(Problem):
        validate(m)


def test_dashboard_auth_csrf_and_controls(store, monkeypatch):
    cfg = SimpleNamespace(admin_user="admin", admin_password="test_password", origin="https://nuqta.example",
                          data=store.db.parent, daily_limit=100000)
    monkeypatch.setattr(main, "store", store)
    monkeypatch.setattr(main, "cfg", cfg)
    auth = ("admin", "test_password")
    async def exercise():
        transport = httpx.ASGITransport(app=main.app)
        async with httpx.AsyncClient(transport=transport, base_url=cfg.origin) as client:
            assert (await client.get("/healthz")).json() == {"ok": True}
            assert (await client.get("/")).status_code == 401
            page = await client.get("/", auth=auth)
            assert "NUQTA" in page.text
            assert "frame-ancestors 'none'" in page.headers["content-security-policy"]
            job = {"kind": "python", "title": "App", "description": "A small app"}
            assert (await client.post("/api/projects", json=job, auth=auth)).status_code == 403
            headers = {"X-NUQTA": "1", "Origin": "https://cross-origin.example"}
            assert (await client.post("/api/projects", json=job, auth=auth, headers=headers)).status_code == 403
            headers["Origin"] = cfg.origin
            response = await client.post("/api/projects", json=job, auth=auth, headers=headers)
            assert response.status_code == 201
            project = await client.get("/api/projects/1", auth=auth)
            assert project.json()["description"] == "A small app"
            queued = await client.post("/api/projects/1/tasks/analyze", auth=auth, headers=headers)
            assert queued.status_code == 202
            stopped = await client.post("/api/control/stop", auth=auth, headers=headers)
            assert stopped.json()["paused"]
            data = (await client.get("/api/dashboard", auth=auth)).json()
            assert data["tasks"][0]["status"] == "cancelled"
            assert data["pending_count"] == 0
            assert data["paused"]
            assert (await client.get("/api/projects/1/files", auth=auth)).status_code == 409

    asyncio.run(exercise())


def test_queue_recovers_an_interrupted_task(store):
    pid = store.add("New", "Requirements", "api", "operator")
    store.queue(pid, "analyze", "operator")
    assert store.claim()["action"] == "analyze"
    store.recover()
    assert store.rows("SELECT status FROM tasks")[0]["status"] == "interrupted"
    assert store.queue(pid, "analyze", "operator") == 2
