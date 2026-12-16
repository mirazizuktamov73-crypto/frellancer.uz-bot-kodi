import json
import sqlite3
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from pathlib import Path

KINDS = ("web", "telegram", "python", "javascript", "api", "database", "android")
MANUAL = {"proposal", "contract", "payment", "delivery"}
EXTERNAL = {"github", "deploy"}


class Problem(Exception):
    pass


def day():
    return datetime.now(timezone(timedelta(hours=5), "Asia/Tashkent")).date().isoformat()


class Store:
    def __init__(self, root):
        root.mkdir(mode=0o700, parents=True, exist_ok=True)
        self.db = root / "nuqta.sqlite3"
        with self.tx() as conn:
            conn.executescript(Path(__file__).with_name("schema.sql").read_text(encoding="utf-8"))

    @contextmanager
    def tx(self, write=False):
        conn = sqlite3.connect(self.db, isolation_level=None, timeout=10)
        conn.row_factory = sqlite3.Row
        conn.execute("PRAGMA foreign_keys=ON")
        try:
            conn.execute("BEGIN IMMEDIATE" if write else "BEGIN")
            yield conn
            conn.commit()
        except BaseException:
            conn.rollback()
            raise
        finally:
            conn.close()

    def rows(self, query, args=()):
        with self.tx() as conn:
            return [dict(r) for r in conn.execute(query, args)]

    @staticmethod
    def audit(conn, actor, event, project=None, detail=""):
        conn.execute("INSERT INTO audit(actor,event,project,detail) VALUES(?,?,?,?)",
                     (actor, event, project, detail))

    @staticmethod
    def notice(conn, message, archive=None, digest=None):
        conn.execute("INSERT INTO notices(message,archive,digest) VALUES(?,?,?)", (message, archive, digest))

    @staticmethod
    def enabled(conn):
        flag = conn.execute("SELECT value FROM settings WHERE key='paused'").fetchone()
        if flag and flag[0] == "1":
            raise Problem("Tizim to‘xtatilgan. Avval uni qayta yoqing.")

    @staticmethod
    def project(conn, pid):
        row = conn.execute("SELECT * FROM projects WHERE id=?", (pid,)).fetchone()
        if row is None:
            raise Problem("Loyiha topilmadi.")
        return dict(row)

    def get(self, pid):
        with self.tx() as conn:
            return self.project(conn, pid)

    def add(self, title, description, kind, actor, source_id=None):
        title, description = title.strip(), description.strip()
        if not 1 <= len(title) <= 160 or not 1 <= len(description) <= 12000 or kind not in KINDS:
            raise Problem("Sarlavha, tavsif yoki loyiha turi noto‘g‘ri.")
        with self.tx(True) as conn:
            if source_id and conn.execute("SELECT 1 FROM projects WHERE source_id=?", (source_id,)).fetchone():
                return None
            pid = conn.execute("INSERT INTO projects(title,description,kind,source_id) VALUES(?,?,?,?)",
                               (title, description, kind, source_id)).lastrowid
            self.audit(conn, actor, "job_added", pid)
            self.notice(conn, f"Yangi loyiha #{pid} — {title}")
            return pid

    def queue(self, pid, action, actor):
        with self.tx(True) as conn:
            self.enabled(conn)
            p = self.project(conn, pid)
            valid = {"analyze": {"new", "analyzed"}, "build": {"approved", "built"}}
            if action not in valid or p["state"] not in valid[action]:
                raise Problem("Loyiha holati bu amal uchun mos emas.")
            if conn.execute("SELECT 1 FROM approvals WHERE project=? AND status='pending'", (pid,)).fetchone():
                raise Problem("Avval ushbu loyihaning kutilayotgan tasdig‘ini hal qiling.")
            return self.insert_task(conn, pid, action, actor, {})

    def insert_task(self, conn, pid, action, actor, payload):
        if conn.execute("SELECT 1 FROM tasks WHERE project=? AND status IN ('queued','running')", (pid,)).fetchone():
            raise Problem("Loyihada faol vazifa bor.")
        tid = conn.execute("INSERT INTO tasks(project,action,actor,payload) VALUES(?,?,?,?)",
                           (pid, action, actor, json.dumps(payload, ensure_ascii=False))).lastrowid
        self.audit(conn, actor, action + "_queued", pid, str(tid))
        return tid

    def request(self, pid, action, actor, *, note="", branch="main", language="uz"):
        with self.tx(True) as conn:
            self.enabled(conn)
            p = self.project(conn, pid)
            if conn.execute("SELECT 1 FROM tasks WHERE project=? AND status IN ('queued','running')", (pid,)).fetchone():
                raise Problem("Loyihada faol vazifa bor.")
            if conn.execute("SELECT 1 FROM approvals WHERE project=? AND action=? AND status='pending'", (pid, action)).fetchone():
                raise Problem("Bu tasdiq allaqachon kutilmoqda.")
            payload = self.approval_payload(p, action, note, branch, language)
            if action == "deploy":
                row = conn.execute("SELECT value FROM settings WHERE key='deploy_target'").fetchone()
                target = json.loads(row[0]) if row else {}
                if not all(target.get(key) for key in ("repo", "workflow", "ref")):
                    raise Problem("Ishonchli GitHub deploy workflow sozlanmagan.")
                payload["target"] = target
            aid = conn.execute("INSERT INTO approvals(project,action,payload,actor) VALUES(?,?,?,?)",
                               (pid, action, json.dumps(payload, ensure_ascii=False), actor)).lastrowid
            self.audit(conn, actor, action + "_requested", pid, str(aid))
            if actor.startswith("web:"):
                self.notice(conn, f"Tasdiq #{aid} — #{pid} {action}. /approve")
            return aid

    @staticmethod
    def approval_payload(p, action, note, branch, language):
        state = p["state"]
        if action == "proposal" and state == "analyzed":
            data = json.loads(p["analysis"])
            if language not in {"uz", "ru", "en"}:
                raise Problem("Til kodi uz, ru yoki en bo‘lishi kerak.")
            return {"language": language, "proposal": data["proposal"][language],
                    "estimate": data["estimate"]}
        if action in {"github", "deploy", "delivery"} and state == "built":
            payload = {"digest": p["digest"], "archive": p["archive"]}
            if action == "github":
                import re
                if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_-]{0,49}", branch):
                    raise Problem("GitHub branch nomi yaroqsiz.")
                payload["branch"] = branch
            if action == "deploy":
                if not p["commit_sha"]:
                    raise Problem("Avval joriy ZIP versiyasini GitHub’ga yuklang.")
                payload.update(repo=p["repo"], commit=p["commit_sha"], branch=p["branch"])
            if action == "delivery":
                if not note.strip() or len(note) > 500:
                    raise Problem("Qabul qiluvchi va yetkazish usulini kiriting.")
                payload["note"] = note.strip()
            return payload
        if action in {"contract", "payment"} and state in {"approved", "built", "delivered"}:
            if not note.strip() or len(note) > 500:
                raise Problem("Amal tafsilotlarini kiriting.")
            return {"note": note.strip()}
        raise Problem("Loyiha holati bu tasdiq uchun mos emas.")

    def decide(self, aid, actor, decision):
        with self.tx(True) as conn:
            self.enabled(conn)
            a = conn.execute("SELECT * FROM approvals WHERE id=?", (aid,)).fetchone()
            if a is None:
                raise Problem("Tasdiq topilmadi.")
            pid, action = a["project"], a["action"]
            p = self.project(conn, pid)
            payload = json.loads(a["payload"])
            tid = None
            if decision == "reject" and a["status"] == "pending":
                status = "rejected"
            elif decision == "complete" and a["status"] == "approved" and action in MANUAL:
                if action == "delivery":
                    if conn.execute("SELECT 1 FROM tasks WHERE project=? AND status IN ('queued','running')", (pid,)).fetchone():
                        raise Problem("Loyihada faol vazifa bor.")
                    if p["state"] != "built" or p["digest"] != payload["digest"]:
                        raise Problem("Yetkaziladigan versiya o‘zgargan.")
                    conn.execute("UPDATE projects SET state='delivered' WHERE id=?", (pid,))
                status = "completed"
            elif decision == "approve" and a["status"] == "pending":
                if conn.execute("SELECT 1 FROM tasks WHERE project=? AND status IN ('queued','running')", (pid,)).fetchone():
                    raise Problem("Loyihada faol vazifa bor.")
                if payload.get("digest") and payload["digest"] != p["digest"]:
                    raise Problem("ZIP versiyasi o‘zgargan.")
                if action == "proposal":
                    if p["state"] != "analyzed":
                        raise Problem("Taklif bosqichi o‘zgargan.")
                    conn.execute("UPDATE projects SET state='approved' WHERE id=?", (pid,))
                if action in EXTERNAL:
                    tid = self.insert_task(conn, pid, action, actor, payload)
                status = "approved"
            else:
                raise Problem("Bu tasdiq uchun amal bajarib bo‘lmaydi.")
            conn.execute("UPDATE approvals SET status=?,task=COALESCE(?,task) WHERE id=?", (status, tid, aid))
            self.audit(conn, actor, action + "_" + status, pid, str(aid))
            return status

    def pause(self, actor, paused):
        with self.tx(True) as conn:
            conn.execute("INSERT OR REPLACE INTO settings VALUES('paused',?)", (str(int(paused)),))
            if paused:
                ceiling = conn.execute("SELECT coalesce(max(id),0) FROM tasks").fetchone()[0]
                conn.execute("INSERT OR REPLACE INTO settings VALUES('stop_at',?)", (str(ceiling),))
                conn.execute("UPDATE tasks SET status='cancelled',detail='Emergency stop' WHERE status='queued'")
                conn.execute("UPDATE approvals SET status='cancelled' WHERE task IN "
                             "(SELECT id FROM tasks WHERE status='cancelled')")
            self.audit(conn, actor, "paused" if paused else "resumed")

    def claim(self):
        with self.tx(True) as conn:
            try:
                self.enabled(conn)
            except Problem:
                return None
            row = conn.execute("SELECT * FROM tasks WHERE status='queued' ORDER BY id LIMIT 1").fetchone()
            if row:
                conn.execute("UPDATE tasks SET status='running',detail='Starting' WHERE id=?", (row["id"],))
                return dict(row)
            return None

    def progress(self, tid, detail):
        with self.tx(True) as conn:
            conn.execute("UPDATE tasks SET detail=? WHERE id=? AND status='running'", (detail, tid))

    def finish(self, task, status, detail, **changes):
        with self.tx(True) as conn:
            row = conn.execute("SELECT status FROM tasks WHERE id=?", (task["id"],)).fetchone()
            if row[0] != "running":
                return
            stop_at = conn.execute("SELECT value FROM settings WHERE key='stop_at'").fetchone()
            if status == "done" and stop_at and task["id"] <= int(stop_at[0]):
                status = "interrupted" if task["action"] in EXTERNAL else "cancelled"
                detail = "Emergency stop. Verify any external side effect."
                changes = {}
            if changes:
                columns = {"state", "analysis", "archive", "digest", "repo", "branch", "commit_sha"}
                if changes.keys() - columns:
                    raise ValueError("Unexpected fields")
                setters = ",".join(f"{key}=?" for key in changes)
                conn.execute(f"UPDATE projects SET {setters} WHERE id=?", (*changes.values(), task["project"]))
                if changes.get("archive"):
                    conn.execute("UPDATE approvals SET status='superseded' WHERE project=? "
                                 "AND action='delivery' AND status='approved' "
                                 "AND json_extract(payload,'$.digest') != ?",
                                 (task["project"], changes["digest"]))
            conn.execute("UPDATE tasks SET status=?,detail=? WHERE id=?", (status, detail, task["id"]))
            approval_status = "completed" if status == "done" else status
            conn.execute("UPDATE approvals SET status=? WHERE task=?", (approval_status, task["id"]))
            self.audit(conn, "worker", task["action"] + "_" + status, task["project"], detail)
            self.notice(conn, f"#{task['project']} · {task['action']}: {status} — {detail[:440]}",
                        changes.get("archive"), changes.get("digest"))

    def recover(self):
        for task in self.rows("SELECT * FROM tasks WHERE status='running'"):
            self.finish(task, "interrupted", "Worker restarted. Verify any external side effect before retrying.")

    def reserve(self, model, amount, cap):
        with self.tx(True) as conn:
            self.enabled(conn)
            today = day()
            spent = conn.execute("SELECT coalesce(sum(micro_usd),0) FROM ai_usage WHERE day=?", (today,)).fetchone()[0]
            if spent + amount > cap:
                raise Problem("Kunlik AI xarajat limiti yetarli emas.")
            return conn.execute("INSERT INTO ai_usage(day,model,micro_usd) VALUES(?,?,?)",
                                (today, model, amount)).lastrowid

    def settle(self, rid, cost, input_tokens, output_tokens):
        with self.tx(True) as conn:
            conn.execute("UPDATE ai_usage SET status='settled',micro_usd=?,input_tokens=?,output_tokens=? WHERE id=?",
                         (cost, input_tokens, output_tokens, rid))

    def money(self, direction, amount, note, actor):
        if direction not in {"income", "expense"} or not 0 < amount <= 10**12 or not 1 <= len(note.strip()) <= 400:
            raise Problem("Summa yoki izoh noto‘g‘ri.")
        with self.tx(True) as conn:
            conn.execute("INSERT INTO ledger(direction,amount,note) VALUES(?,?,?)", (direction, amount, note.strip()))
            self.audit(conn, actor, "ledger_" + direction, detail=str(amount))

    def setting(self, key):
        result = self.rows("SELECT value FROM settings WHERE key=?", (key,))
        return result[0]["value"] if result else None

    def set_setting(self, key, value):
        with self.tx(True) as conn:
            conn.execute("INSERT OR REPLACE INTO settings VALUES(?,?)", (key, value))
