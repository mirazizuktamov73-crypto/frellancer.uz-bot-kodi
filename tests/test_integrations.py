import asyncio
import json
from types import SimpleNamespace
from zipfile import ZipFile

import httpx
import pytest

from app.ai import AI
from app.artifacts import checksum
from app.integrations import GitHub, import_jobs
from app.store import Problem, Store
from app.telegram import Telegram

from test_workflow import ANALYSIS, analyze, approve_proposal


def test_openai_responses_and_daily_budget(tmp_path):
    s = Store(tmp_path)
    calls = []

    def transport(request):
        calls.append(json.loads(request.content))
        assert request.url.path == "/v1/responses"
        assert request.headers["authorization"] == "Bearer test_openai"
        return httpx.Response(200, json={
            "status": "completed",
            "usage": {"input_tokens": 500, "output_tokens": 180},
            "output": [{"type": "message", "content": [{"type": "output_text", "text": json.dumps(ANALYSIS)}]}],
        })

    async def exercise():
        cfg = SimpleNamespace(openai_key="test_openai", analysis_model="gpt-4o-mini", daily_limit=100000)
        project = {"title": "Site", "description": "Web site", "kind": "web"}
        async with httpx.AsyncClient(transport=httpx.MockTransport(transport)) as client:
            ai = AI(cfg, s, client)
            assert (await ai.analyze(project)).estimate.hours_min == 2
            cfg.daily_limit = 1
            with pytest.raises(Problem, match="limit"):
                await ai.analyze(project)
    asyncio.run(exercise())
    assert len(calls) == 1
    assert calls[0]["text"]["format"]["strict"]
    assert calls[0]["store"] is False
    usage = s.rows("SELECT status,micro_usd FROM ai_usage")
    assert usage == [{"status": "settled", "micro_usd": 183}]


def test_failed_openai_request_preserves_reservation(tmp_path):
    s = Store(tmp_path)
    cfg = SimpleNamespace(openai_key="test", analysis_model="gpt-4o-mini", daily_limit=100000)

    async def exercise():
        async with httpx.AsyncClient(transport=httpx.MockTransport(lambda _: httpx.Response(503))) as client:
            with pytest.raises(Problem, match="503"):
                await AI(cfg, s, client).analyze({"title": "a", "description": "b", "kind": "web"})
    asyncio.run(exercise())
    assert s.rows("SELECT status FROM ai_usage") == [{"status": "reserved"}]


def test_authorized_feed_filter_and_deduplication(tmp_path):
    s = Store(tmp_path)
    cfg = SimpleNamespace(feed_url="https://feed.example/jobs", feed_token="test", feed_keywords=("python",))
    def transport(request):
        assert request.headers["authorization"] == "Bearer test"
        return httpx.Response(200, json={"jobs": [
            {"id": "job-1", "title": "Python app", "description": "Build a tool", "kind": "python"},
            {"id": "job-2", "title": "Blog", "description": "Make a blog", "kind": "web"},
        ]})
    async def exercise():
        async with httpx.AsyncClient(transport=httpx.MockTransport(transport)) as client:
            for _ in range(2):
                await import_jobs(cfg, s, client)
    asyncio.run(exercise())
    assert s.rows("SELECT source_id FROM projects") == [{"source_id": "feed.example:job-1"}]
    assert len(s.rows("SELECT id FROM notices")) == 1


def test_telegram_owner_private_chat_and_update_deduplication(tmp_path):
    s = Store(tmp_path)
    cfg = SimpleNamespace(telegram_users={42}, telegram_token="test")
    messages = []
    def transport(request):
        assert request.url.path == "/bottest/sendMessage"
        messages.append(json.loads(request.content))
        return httpx.Response(200, json={"ok": True, "result": {}})
    async def exercise():
        async with httpx.AsyncClient(transport=httpx.MockTransport(transport)) as client:
            bot = Telegram(cfg, s, client)
            for uid, kind in [(43, "private"), (42, "group"), (42, "private"), (42, "private")]:
                await bot.handle({"update_id": 1, "message": {"from": {"id": uid},
                                 "chat": {"id": uid, "type": kind}, "text": "/new web | Site | Brief"}})
    asyncio.run(exercise())
    assert len(s.rows("SELECT id FROM projects")) == 1
    assert len(messages) == 1 and messages[0]["chat_id"] == 42


def test_github_publish_and_dispatch_approved_snapshot(tmp_path):
    s = Store(tmp_path)
    pid = analyze(s)
    approve_proposal(s, pid)
    s.queue(pid, "build", "operator")
    task = s.claim()
    output = tmp_path / "artifacts"
    output.mkdir()
    path = output / "project-1-2.zip"
    with ZipFile(path, "w") as archive:
        archive.writestr("README.md", "Readme")
        archive.writestr("index.html", "<html></html>")
    digest = checksum(path)
    s.finish(task, "done", "ZIP", archive=path.name, digest=digest, state="built")
    target = {"repo": "alice/trusted", "workflow": "pages.yml", "ref": "main"}
    s.set_setting("deploy_target", json.dumps(target))
    publish_id = s.request(pid, "github", "operator", branch="release")
    assert s.claim() is None
    s.decide(publish_id, "operator", "approve")
    task = s.claim()
    commits = "1" * 40, "2" * 40, "3" * 40
    repo = "alice/nuqta-example-1"
    base = "/repos/" + repo
    marker = "Managed by NUQTA example project 1"
    metadata = {"full_name": repo, "private": True, "description": marker, "default_branch": "main"}
    routes = {
        ("GET", "/user"): (200, {"login": "alice"}),
        ("GET", base): (404, {}),
        ("POST", "/user/repos"): (201, metadata),
        ("GET", base + "/git/ref/heads/release"): (404, {}),
        ("GET", base + "/git/ref/heads/main"): (200, {"object": {"sha": commits[0]}}),
        ("GET", base + "/git/commits/" + commits[0]): (200, {"message": "Initial"}),
        ("POST", base + "/git/trees"): (201, {"sha": commits[1]}),
        ("POST", base + "/git/commits"): (201, {"sha": commits[2]}),
        ("POST", base + "/git/refs"): (201, {}),
        ("GET", base + "/git/commits/" + commits[2]): (200, {}),
        ("POST", "/repos/alice/trusted/actions/workflows/pages.yml/dispatches"): (200, {"workflow_run_id": 7}),
    }
    sent = {}
    def transport(request):
        method, endpoint = request.method, request.url.path
        assert request.headers["authorization"] == "Bearer test"
        if request.content:
            sent[endpoint] = json.loads(request.content)
        status, result = routes[(method, endpoint)]
        return httpx.Response(status, json=result)

    async def exercise():
        cfg = SimpleNamespace(github_token="test", github_owner="alice", data=tmp_path,
                              deploy_repo=target["repo"], deploy_workflow=target["workflow"], deploy_ref=target["ref"])
        async with httpx.AsyncClient(transport=httpx.MockTransport(transport)) as client:
            github = GitHub(cfg, client)
            result = await github.publish(s.get(pid), json.loads(task["payload"]), "example")
            s.finish(task, "done", "Published", **result)
            did = s.request(pid, "deploy", "operator")
            assert s.claim() is None
            s.decide(did, "operator", "approve")
            deploy_task = s.claim()
            payload = json.loads(deploy_task["payload"])
            cfg.deploy_ref = "other"
            with pytest.raises(Problem, match="o‘zgargan"):
                await github.deploy(payload)
            cfg.deploy_ref = "main"
            assert "Run 7" in await github.deploy(payload)
    asyncio.run(exercise())
    assert sent["/user/repos"]["private"]
    assert sent[base + "/git/refs"]["ref"] == "refs/heads/release"
    inputs = sent["/repos/alice/trusted/actions/workflows/pages.yml/dispatches"]["inputs"]
    assert inputs == {"project_repo": repo, "project_commit": commits[2], "archive_sha256": digest}
