import hmac
import json
import time
from pathlib import Path

from fastapi import Depends, FastAPI, HTTPException, Request
from fastapi.responses import FileResponse
from fastapi.security import HTTPBasic, HTTPBasicCredentials
from fastapi.staticfiles import StaticFiles
from pydantic import BaseModel, Field

from .artifacts import archive_path
from .config import Settings
from .metrics import metrics
from .store import Problem, Store, day

STATIC = Path(__file__).with_name("static")
cfg = Settings()
store = Store(cfg.data)
app = FastAPI(title="NUQTA AI Freelancer v1.0", docs_url=None, redoc_url=None, openapi_url=None)
app.mount("/static", StaticFiles(directory=STATIC), name="static")
basic = HTTPBasic(auto_error=False)


def auth(creds: HTTPBasicCredentials | None = Depends(basic)):
    if not cfg.admin_password:
        raise HTTPException(503, "ADMIN_PASSWORD sozlanmagan.")
    if creds is not None:
        user_ok = hmac.compare_digest(creds.username.encode(), cfg.admin_user.encode())
        pass_ok = hmac.compare_digest(creds.password.encode(), cfg.admin_password.encode())
        if user_ok and pass_ok:
            return "web:" + cfg.admin_user
    raise HTTPException(401, "Kirish talab qilinadi.", headers={"WWW-Authenticate": 'Basic realm="NUQTA"'})


def write_actor(request: Request, actor: str = Depends(auth)):
    origin = request.headers.get("origin")
    allowed = cfg.origin or str(request.base_url).rstrip("/")
    if request.headers.get("x-nuqta") != "1" or (origin and origin != allowed):
        raise HTTPException(403, "So‘rov manbasi tasdiqlanmadi.")
    return actor


@app.middleware("http")
async def headers(request, call_next):
    response = await call_next(request)
    response.headers["Content-Security-Policy"] = "default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'"
    response.headers["X-Content-Type-Options"] = "nosniff"
    response.headers["Referrer-Policy"] = "no-referrer"
    response.headers["Cache-Control"] = "no-store"
    return response


@app.exception_handler(Problem)
async def problem(_, exc):
    from fastapi.responses import JSONResponse
    return JSONResponse({"detail": str(exc)}, status_code=409)


class Job(BaseModel):
    title: str = Field(max_length=160)
    description: str = Field(max_length=12000)
    kind: str = Field(max_length=20)


class ApprovalInput(BaseModel):
    action: str = Field(max_length=30)
    note: str = Field(default="", max_length=500)
    branch: str = Field(default="main", max_length=50)
    language: str = Field(default="uz", max_length=2)


class Decision(BaseModel):
    decision: str = Field(max_length=10)


class Money(BaseModel):
    direction: str = Field(max_length=8)
    amount: int
    note: str = Field(max_length=400)


@app.get("/healthz")
def health():
    store.rows("SELECT 1")
    return {"ok": True}


@app.get("/", dependencies=[Depends(auth)])
def home():
    return FileResponse(STATIC / "index.html")


@app.get("/api/dashboard", dependencies=[Depends(auth)])
def dashboard(page: int = 1):
    page = min(max(page, 1), 1000000)
    project_total = store.rows("SELECT count(*) AS total FROM projects")[0]["total"]
    heartbeat = float(store.setting("worker_heartbeat") or 0)
    return {
        "projects": store.rows("SELECT id,title,kind,state,archive,repo,branch,commit_sha,created FROM projects ORDER BY id DESC LIMIT 30 OFFSET ?", ((page - 1) * 30,)),
        "page": page, "has_next_page": page * 30 < project_total, "worker_online": 0 <= time.time() - heartbeat < 25,
        "counts": store.rows("SELECT state,count(*) AS total FROM projects GROUP BY state"),
        "approvals": store.rows("SELECT * FROM approvals WHERE status IN ('pending','approved') ORDER BY status='pending' DESC,id DESC LIMIT 50"),
        "pending_count": store.rows("SELECT count(*) AS total FROM approvals WHERE status='pending'")[0]["total"],
        "tasks": store.rows("SELECT id,project,action,status,detail FROM tasks ORDER BY id DESC LIMIT 30"),
        "audit": store.rows("SELECT * FROM audit ORDER BY id DESC LIMIT 40"),
        "ledger": store.rows("SELECT direction,sum(amount) AS total FROM ledger GROUP BY direction"),
        "expenses": store.rows("SELECT * FROM ledger ORDER BY id DESC LIMIT 20"),
        "usage": store.rows("SELECT model,status,count(*) AS calls,sum(micro_usd) AS micro_usd,"
                            "sum(input_tokens) AS input_tokens,sum(output_tokens) AS output_tokens "
                            "FROM ai_usage WHERE day=? GROUP BY model,status", (day(),)),
        "daily_limit": cfg.daily_limit,
        "metrics": metrics(cfg.data),
        "paused": store.setting("paused") == "1",
        "integrations": json.loads(store.setting("integrations") or "{}"),
    }


@app.get("/api/projects/{pid}", dependencies=[Depends(auth)])
def project(pid: int):
    p = store.get(pid)
    if p["analysis"]:
        p["analysis"] = json.loads(p["analysis"])
    return p


@app.post("/api/projects", status_code=201)
def create(job: Job, actor=Depends(write_actor)):
    return {"id": store.add(job.title, job.description, job.kind, actor)}


@app.post("/api/projects/{pid}/tasks/{action}", status_code=202)
def task(pid: int, action: str, actor=Depends(write_actor)):
    return {"task": store.queue(pid, action, actor)}


@app.post("/api/projects/{pid}/approvals", status_code=201)
def approval(pid: int, data: ApprovalInput, actor=Depends(write_actor)):
    values = data.model_dump()
    action = values.pop("action")
    return {"approval": store.request(pid, action, actor, **values)}


@app.post("/api/approvals/{aid}")
def decide(aid: int, data: Decision, actor=Depends(write_actor)):
    return {"status": store.decide(aid, actor, data.decision)}


@app.get("/api/projects/{pid}/files", dependencies=[Depends(auth)])
def files(pid: int):
    p = store.get(pid)
    path = archive_path(cfg.data, p["archive"], p["digest"])
    return FileResponse(path, filename=path.name, media_type="application/zip")


@app.post("/api/ledger")
def ledger(data: Money, actor=Depends(write_actor)):
    store.money(data.direction, data.amount, data.note, actor)
    return {"ok": True}


@app.post("/api/control/{action}")
def control(action: str, actor=Depends(write_actor)):
    if action not in {"stop", "resume"}:
        raise HTTPException(404)
    store.pause(actor, action == "stop")
    return {"paused": action == "stop"}
