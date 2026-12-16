import asyncio
import json
import logging

import httpx

from .artifacts import archive_path
from .metrics import metrics
from .store import Problem

LOG = logging.getLogger("nuqta.telegram")
HELP = """/jobs [sahifa] — yangi loyihalar
/new web | Sarlavha | Tavsif (web, telegram, python, javascript, api, database, android)
/analyze 1 · /build 1 · /status 1 · /files 1
/approve — kutilayotgan tasdiqlar
/approve 1 · /reject 1 · /complete 1
/request 1 proposal uz · /request 1 github main
/request 1 delivery qabul qiluvchi va kanal
/request 1 contract tafsilot · /request 1 payment tafsilot
/response 1 ru (uz, ru, en) · /deploy 1
/projects [sahifa] · /income · /expenses
/income 100000 Izoh · /expenses 5000 Izoh
/server · /stop · /resume"""


class Telegram:
    def __init__(self, cfg, store, client):
        self.cfg, self.store, self.client = cfg, store, client

    async def api(self, action, *, data=None, file=None, timeout=20):
        url = f"https://api.telegram.org/bot{self.cfg.telegram_token}/{action}"
        try:
            if file:
                response = await self.client.post(url, data=data, files={"document": file}, timeout=timeout)
            else:
                response = await self.client.post(url, json=data, timeout=timeout)
        except httpx.HTTPError:
            raise Problem("Telegram bilan aloqa uzildi.") from None
        try:
            payload = response.json()
        except ValueError:
            raise Problem(f"Telegram HTTP {response.status_code}.") from None
        if not response.is_success or not payload.get("ok"):
            raise Problem(f"Telegram HTTP {response.status_code}.")
        return payload["result"]

    async def send(self, user, body):
        for index in range(0, len(body), 1800):
            await self.api("sendMessage", data={"chat_id": user, "text": body[index:index + 1800]})

    async def poll(self):
        offset = None
        while True:
            try:
                data = {"timeout": 25, "allowed_updates": ["message"]}
                if offset is not None:
                    data["offset"] = offset
                updates = await self.api("getUpdates", data=data, timeout=35)
                if not updates:
                    offset = None
                for update in updates:
                    await self.handle(update)
                    offset = update["update_id"] + 1
            except Problem as exc:
                LOG.warning("%s", exc)
                await asyncio.sleep(5)

    async def handle(self, update):
        msg = update.get("message", {})
        user = msg.get("from", {}).get("id")
        chat = msg.get("chat", {})
        text = msg.get("text", "")
        if user not in self.cfg.telegram_users or chat.get("type") != "private" or chat.get("id") != user:
            return
        if not text.startswith("/"):
            return
        with self.store.tx(True) as conn:
            conn.execute("DELETE FROM telegram_updates WHERE created < datetime('now','-2 days')")
            result = conn.execute("INSERT OR IGNORE INTO telegram_updates(id) VALUES(?)", (update["update_id"],))
            if not result.rowcount:
                return
        command, _, args = text.strip().partition(" ")
        try:
            result = await self.command(user, command.split("@")[0], args.strip())
        except (ValueError, IndexError):
            result = "Buyruq formati yaroqsiz. /start"
        except Problem as exc:
            result = str(exc)
        if result:
            await self.send(user, result)

    async def command(self, user, cmd, args):
        s = self.store
        actor = f"telegram:{user}"
        if cmd in {"/start", "/help"}:
            if cmd == "/help":
                return HELP
            if s.setting("paused") == "1":
                s.pause(actor, False)
            with s.tx(True) as conn:
                key = f"telegram:{user}"
                if not conn.execute("SELECT 1 FROM settings WHERE key=?", (key,)).fetchone():
                    newest = conn.execute("SELECT coalesce(max(id),0) FROM notices").fetchone()[0]
                    conn.execute("INSERT INTO settings VALUES(?,?)", (f"notice:{user}", str(newest)))
                    conn.execute("INSERT INTO settings VALUES(?,?)", (key, "1"))
            return "NUQTA AI Freelancer v1.0\n\n" + HELP
        if cmd in {"/stop", "/resume"}:
            s.pause(actor, cmd == "/stop")
            return "Tizim to‘xtatildi." if cmd == "/stop" else "Tizim qayta yoqildi."
        if cmd in {"/jobs", "/projects"}:
            where = "WHERE state IN ('new','analyzed')" if cmd == "/jobs" else ""
            page = min(max(int(args or "1"), 1), 1000000)
            rows = s.rows(f"SELECT id,title,state FROM projects {where} ORDER BY id DESC LIMIT 16 OFFSET ?",
                          ((page - 1) * 15,))
            if not rows:
                return "Loyiha yo‘q."
            text = "\n".join(f"#{p['id']} [{p['state']}] {p['title']}" for p in rows[:15])
            return text + (f"\n\n{cmd} {page + 1}" if len(rows) > 15 else "")
        if cmd == "/new":
            kind, title, desc = (p.strip() for p in args.split("|", 2))
            return f"Loyiha #{s.add(title, desc, kind, actor)} qo‘shildi."
        if cmd in {"/income", "/expenses"}:
            direction = "income" if cmd == "/income" else "expense"
            if args:
                amount, note = args.split(maxsplit=1)
                s.money(direction, int(amount), note, actor)
            value = s.rows("SELECT coalesce(sum(amount),0) AS total FROM ledger WHERE direction=?", (direction,))[0]["total"]
            return f"{value:,} UZS"
        if cmd == "/server":
            m = metrics(self.cfg.data)
            return f"CPU {m['cpu']}% · RAM {m['ram']}% ({m['ram_mb']} MB) · Disk {m['disk']}% ({m['disk_free_mb']} MB bo‘sh)"
        if cmd == "/approve" and not args:
            rows = s.rows("SELECT * FROM approvals WHERE status='pending' ORDER BY id LIMIT 8")
            return "\n\n".join(f"#{a['id']} · #{a['project']} {a['action']}\n{a['payload'][:1800]}" for a in rows) or "Tasdiq kutilmayapti."
        if cmd in {"/approve", "/reject", "/complete"}:
            return f"Tasdiq #{args} — {s.decide(int(args), actor, cmd[1:])}"
        if cmd in {"/analyze", "/build"}:
            return f"Vazifa #{s.queue(int(args), cmd[1:], actor)} navbatda."
        if cmd == "/deploy":
            return f"Tasdiq #{s.request(int(args), 'deploy', actor)} kutilmoqda. /approve"
        if cmd == "/request":
            parts = args.split(maxsplit=2)
            pid, action = parts[:2]
            value = parts[2] if len(parts) == 3 else ""
            aid = s.request(int(pid), action, actor, note=value, branch=value or "main", language=value or "uz")
            payload = s.rows("SELECT payload FROM approvals WHERE id=?", (aid,))[0]["payload"]
            return f"Tasdiq #{aid}\n{payload}"
        if cmd == "/status":
            p = s.get(int(args))
            recent = s.rows("SELECT action,status,detail FROM tasks WHERE project=? ORDER BY id DESC LIMIT 4", (p["id"],))
            text = f"#{p['id']} {p['title']} · {p['state']}\n" + "\n".join(
                f"{r['action']} · {r['status']} · {r['detail'][:250]}" for r in recent)
            if p["analysis"]:
                a = json.loads(p["analysis"])
                e = a["estimate"]
                text += f"\n{e['hours_min']}–{e['hours_max']} soat · {e['uzs_min']:,}–{e['uzs_max']:,} UZS"
                text += "\n" + "\n".join(a["requirements"])[:1600]
            return text
        if cmd == "/response":
            pid, lang = args.split()
            p = s.get(int(pid))
            if lang not in {"uz", "ru", "en"} or not p["analysis"]:
                raise Problem("Tahlil va uz/ru/en til kodi talab qilinadi.")
            a = json.loads(p["analysis"])
            return a["proposal"][lang] + "\n\n" + a["response"][lang]
        if cmd == "/files":
            p = s.get(int(args))
            await self.send_archive(user, p["archive"], p["digest"])
            return None
        return "Buyruqlar uchun /start."

    async def send_archive(self, user, archive, digest):
        path = await asyncio.to_thread(archive_path, self.cfg.data, archive, digest)
        if path.stat().st_size >= 50_000_000:
            raise Problem("ZIP Telegram limitidan katta. Paneldan yuklab oling.")
        with path.open("rb") as file:
            await self.api("sendDocument", data={"chat_id": user},
                           file=(path.name, file, "application/zip"), timeout=90)

    async def notices(self):
        while True:
            try:
                users = [user for user in self.cfg.telegram_users if self.store.setting(f"telegram:{user}")]
                if users and self.store.setting("paused") != "1":
                    for user in users:
                        for row in self.store.rows(
                            "SELECT id,message,archive,digest FROM notices WHERE id>? ORDER BY id LIMIT 5",
                            (int(self.store.setting(f"notice:{user}") or 0),)):
                            try:
                                await self.send(user, row["message"])
                                if row["archive"]:
                                    try:
                                        await self.send_archive(user, row["archive"], row["digest"])
                                    except Problem as exc:
                                        await self.send(user, f"Avtomatik ZIP yuborilmadi. /files yoki panel. {exc}")
                            except Problem as exc:
                                LOG.warning("%s", exc)
                                break
                            self.store.set_setting(f"notice:{user}", str(row["id"]))
            except Problem as exc:
                LOG.warning("%s", exc)
            await asyncio.sleep(3)
