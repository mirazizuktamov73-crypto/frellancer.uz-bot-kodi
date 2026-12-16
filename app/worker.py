import asyncio
import json
import logging
import os
import time
import uuid
from contextlib import contextmanager

import httpx

from .ai import AI
from .artifacts import build
from .config import Settings
from .integrations import GitHub, import_jobs
from .store import EXTERNAL, Problem, Store
from .telegram import Telegram

LOG = logging.getLogger("nuqta")


@contextmanager
def singleton(path):
    with path.open("a+b") as handle:
        if os.name == "nt":
            import msvcrt
            if handle.tell() == 0:
                handle.write(b"0")
                handle.flush()
            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
        else:
            import fcntl
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


async def execute(cfg, store, client, task):
    project = store.get(task["project"])
    action = task["action"]
    payload = json.loads(task["payload"])
    if action == "analyze":
        analysis = await AI(cfg, store, client).analyze(project)
        return "AI analysis and proposals ready.", {"state": "analyzed", "analysis": analysis.model_dump_json()}
    if action == "build":
        changes = await build(cfg, store, AI(cfg, store, client), task, project)
        return "Isolated tests passed. ZIP ready.", changes
    if action == "github":
        changes = await GitHub(cfg, client).publish(project, payload, store.setting("installation"))
        return f"{changes['repo']} @ {changes['commit_sha']}", changes
    if action == "deploy":
        return await GitHub(cfg, client).deploy(payload), {}
    raise RuntimeError("Unknown task")


async def work(cfg, store, client):
    next_feed = 0
    while True:
        if cfg.feed_url and time.monotonic() >= next_feed and store.setting("paused") != "1":
            next_feed = time.monotonic() + 300
            try:
                await import_jobs(cfg, store, client)
            except Problem as exc:
                with store.tx(True) as conn:
                    store.audit(conn, "worker", "feed_failed", detail=str(exc))
        task = store.claim()
        if not task:
            await asyncio.sleep(0.55)
            continue
        run = asyncio.create_task(execute(cfg, store, client, task))
        try:
            while not run.done():
                stop_at = int(store.setting("stop_at") or 0)
                if task["id"] <= stop_at:
                    run.cancel()
                    await asyncio.gather(run, return_exceptions=True)
                    status = "interrupted" if task["action"] in EXTERNAL else "cancelled"
                    detail = ("Emergency stop. Verify external side effects."
                              if status == "interrupted" else "Emergency stop.")
                    store.finish(task, status, detail)
                    break
                await asyncio.wait({run}, timeout=0.3)
            else:
                detail, changes = run.result()
                store.finish(task, "done", detail, **changes)
        except Problem as exc:
            store.finish(task, "failed", str(exc))
        except Exception as exc:
            LOG.error("Worker task %s (%s)", task["id"], type(exc).__name__)
            store.finish(task, "failed", "Ichki xato: " + type(exc).__name__)
        finally:
            if not run.done():
                run.cancel()
                await asyncio.gather(run, return_exceptions=True)


async def heartbeat(store):
    while True:
        store.set_setting("worker_heartbeat", str(time.time()))
        await asyncio.sleep(8)


async def main():
    cfg = Settings()
    store = Store(cfg.data)
    with singleton(cfg.data / "worker.lock"):
        store.recover()
        store.set_setting("deploy_target", json.dumps({
            "repo": cfg.deploy_repo, "workflow": cfg.deploy_workflow, "ref": cfg.deploy_ref,
        }))
        store.set_setting("integrations", json.dumps({
            "OpenAI": bool(cfg.openai_key), "Telegram": bool(cfg.telegram_token and cfg.telegram_users),
            "GitHub": bool(cfg.github_token and cfg.github_owner),
            "Authorized feed": bool(cfg.feed_url), "Android": bool(cfg.android_image),
            "Deploy": bool(cfg.deploy_repo and cfg.deploy_workflow and cfg.deploy_ref),
        }))
        if not store.setting("installation"):
            store.set_setting("installation", uuid.uuid4().hex[:16])
        async with httpx.AsyncClient(timeout=25, trust_env=False) as client:
            async with asyncio.TaskGroup() as group:
                group.create_task(work(cfg, store, client))
                group.create_task(heartbeat(store))
                if cfg.telegram_token and cfg.telegram_users:
                    bot = Telegram(cfg, store, client)
                    group.create_task(bot.poll())
                    group.create_task(bot.notices())
                else:
                    LOG.warning("Telegram requires TELEGRAM_BOT_TOKEN and TELEGRAM_USER_IDS.")


if __name__ == "__main__":
    logging.basicConfig(level=logging.WARNING)
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        pass
