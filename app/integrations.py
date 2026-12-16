import json
import re
from urllib.parse import quote, urlsplit
from zipfile import ZipFile

import httpx

from .artifacts import archive_path
from .store import KINDS, Problem

GH_NAME = re.compile(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\Z")


class GitHub:
    def __init__(self, cfg, client):
        self.cfg, self.client = cfg, client

    async def api(self, method, route, body=None, missing=False):
        if not self.cfg.github_token:
            raise Problem("GITHUB_TOKEN sozlanmagan.")
        try:
            response = await self.client.request(method, "https://api.github.com/" + route,
                                                 json=body, headers={
                                                     "Authorization": f"Bearer {self.cfg.github_token}",
                                                     "Accept": "application/vnd.github+json",
                                                     "X-GitHub-Api-Version": "2026-03-10",
                                                 })
        except httpx.HTTPError:
            raise Problem("GitHub aloqasi uzildi. Takrorlashdan oldin tashqi natijani tekshiring.") from None
        if response.status_code == 404 and missing:
            return None
        if not response.is_success:
            raise Problem(f"GitHub HTTP {response.status_code}. Ruxsatlar va GitHub holatini tekshiring.")
        return response.json() if response.content else {}

    async def publish(self, project, payload, installation):
        source = archive_path(self.cfg.data, payload["archive"], payload["digest"])
        owner = self.cfg.github_owner
        if not GH_NAME.fullmatch(owner):
            raise Problem("GITHUB_OWNER sozlanmagan yoki yaroqsiz.")
        account = await self.api("GET", "user")
        if account["login"].casefold() != owner.casefold():
            raise Problem("Token egasi GITHUB_OWNER bilan mos kelmadi.")
        repo = f"nuqta-{installation}-{project['id']}"
        marker = f"Managed by NUQTA {installation} project {project['id']}"
        api = f"repos/{owner}/{repo}"
        metadata = await self.api("GET", api, missing=True)
        if metadata is None:
            metadata = await self.api("POST", "user/repos", {
                "name": repo, "private": True, "auto_init": True, "description": marker,
            })
        if not metadata["private"] or metadata["description"] != marker or metadata["full_name"].lower() != f"{owner}/{repo}".lower():
            raise Problem("GitHub repozitoriysi kutilgan xususiy repozitoriyga mos kelmadi.")
        branch = payload["branch"]
        ref = f"heads/{quote(branch, safe='')}"
        current = await self.api("GET", f"{api}/git/ref/{ref}", missing=True)
        if current is None:
            base = await self.api("GET", f"{api}/git/ref/heads/{quote(metadata['default_branch'], safe='')}")
            old = base["object"]["sha"]
        else:
            old = current["object"]["sha"]
        message = "NUQTA artifact " + payload["digest"]
        current_commit = await self.api("GET", f"{api}/git/commits/{old}")
        if current and current_commit["message"] == message:
            return {"repo": metadata["full_name"], "branch": branch, "commit_sha": old}
        with ZipFile(source) as files:
            tree_entries = [{"path": name, "type": "blob", "mode": "100644",
                             "content": files.read(name).decode("utf-8")}
                            for name in files.namelist() if name not in {"app-debug.apk", "test-log.txt"}]
        tree = await self.api("POST", f"{api}/git/trees", {"tree": tree_entries})
        commit = await self.api("POST", f"{api}/git/commits", {"message": message, "tree": tree["sha"], "parents": [old]})
        if current:
            await self.api("PATCH", f"{api}/git/refs/{ref}", {"sha": commit["sha"], "force": False})
        else:
            await self.api("POST", f"{api}/git/refs", {"ref": f"refs/{ref}", "sha": commit["sha"]})
        return {"repo": metadata["full_name"], "branch": branch, "commit_sha": commit["sha"]}

    async def deploy(self, payload):
        cfg = self.cfg
        if payload.get("target") != {"repo": cfg.deploy_repo, "workflow": cfg.deploy_workflow, "ref": cfg.deploy_ref}:
            raise Problem("Deploy manzili tasdiqdan so‘ng o‘zgargan.")
        if (not re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", cfg.deploy_repo) or
                not re.fullmatch(r"[A-Za-z0-9_.-]+\.ya?ml", cfg.deploy_workflow) or not cfg.deploy_ref):
            raise Problem("Ishonchli GitHub deploy workflow sozlanmagan.")
        archive_path(cfg.data, payload["archive"], payload["digest"])
        await self.api("GET", f"repos/{payload['repo']}/git/commits/{payload['commit']}")
        result = await self.api("POST", f"repos/{cfg.deploy_repo}/actions/workflows/{cfg.deploy_workflow}/dispatches", {
            "ref": cfg.deploy_ref,
            "inputs": {"project_repo": payload["repo"], "project_commit": payload["commit"],
                       "archive_sha256": payload["digest"]},
        })
        run = result.get("workflow_run_id")
        return f"Deploy workflow requested for {payload['commit']}." + (
            f" Run {run}." if run else " Verify completion in GitHub Actions.")


async def import_jobs(cfg, store, client):
    if not cfg.feed_url:
        return
    url = urlsplit(cfg.feed_url)
    if url.scheme != "https" or not url.hostname or url.username or url.password:
        raise Problem("AUTHORIZED_JOB_FEED_URL HTTPS manzil bo‘lishi kerak.")
    headers = {"Authorization": f"Bearer {cfg.feed_token}"} if cfg.feed_token else {}
    data = bytearray()
    try:
        async with client.stream("GET", cfg.feed_url, headers=headers, timeout=20) as response:
            if not response.is_success:
                raise Problem(f"Authorized feed HTTP {response.status_code}.")
            async for chunk in response.aiter_bytes():
                data.extend(chunk)
                if len(data) > 1024 * 1024:
                    raise Problem("Authorized feed hajmi chegaradan oshdi.")
        jobs = json.loads(data)["jobs"]
    except (httpx.HTTPError, ValueError, KeyError, TypeError):
        raise Problem("Authorized feed HTTPS yoki JSON xatosi.") from None
    if not isinstance(jobs, list) or len(jobs) > 200:
        raise Problem("Authorized feed jobs maydoni yaroqsiz.")
    for job in jobs:
        if not isinstance(job, dict) or not all(isinstance(job.get(k), str) for k in ("id", "title", "description", "kind")):
            continue
        jid, title, desc, kind = (job[k].strip() for k in ("id", "title", "description", "kind"))
        if not jid or len(jid) > 150 or not 1 <= len(title) <= 160 or not 1 <= len(desc) <= 12000 or kind not in KINDS:
            continue
        if cfg.feed_keywords and not any(k in f"{title} {desc}".casefold() for k in cfg.feed_keywords):
            continue
        store.add(title, desc, kind, "authorized-feed", f"{url.hostname}:{jid}")
