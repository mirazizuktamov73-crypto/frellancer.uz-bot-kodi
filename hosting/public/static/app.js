"use strict";

const labels = {
  overview:["Umumiy ko‘rinish","Обзор","Overview"], projects:["Loyihalar","Проекты","Projects"],
  reviews:["Tasdiqlar","Согласования","Approvals"], finance:["Moliya","Финансы","Finances"],
  monitor:["Monitoring","Мониторинг","Monitoring"], stop:["Favqulodda to‘xtatish","Аварийная остановка","Emergency stop"],
  resume:["Qayta yoqish","Возобновить","Resume"], new:["Yangi loyiha","Новый проект","New project"],
  title:["Sarlavha","Название","Title"], type:["Turi","Тип","Type"], brief:["Mijoz talabi","Запрос клиента","Customer request"],
  save:["Saqlash","Сохранить","Save"], amount:["Summa (UZS)","Сумма (UZS)","Amount (UZS)"], note:["Izoh","Примечание","Note"],
  income:["Daromad","Доход","Income"], expense:["Xarajat","Расход","Expense"], usage:["AI API sarfi","Расходы API","AI API usage"],
  progress:["Vazifalar va xatolar","Задачи и ошибки","Tasks and errors"], audit:["Audit jurnali","Журнал аудита","Audit log"],
  integration:["Integratsiyalar","Интеграции","Integrations"], paused:["To‘xtatilgan","Остановлено","Paused"],
  running:["Ishlamoqda","В работе","Running"], active:["Faol loyihalar","Активные проекты","Active projects"],
  completed:["Yakunlangan","Завершено","Completed"], built:["ZIP tayyor","ZIP готов","ZIP ready"],
  delivered:["Yetkazilgan","Передано","Delivered"], approved:["Tasdiqlangan","Одобрено","Approved"],
  analyzed:["Tahlil qilingan","Проанализировано","Analyzed"], empty:["Hali ma’lumot yo‘q","Пока нет данных","No entries yet"],
  approve:["Tasdiqlash","Одобрить","Approve"], reject:["Rad etish","Отклонить","Reject"],
  complete:["Bajarilganini qayd etish","Отметить исполнение","Record as done"],
  analyze:["Tahlil qilish","Анализировать","Analyze"], build:["Ishlab chiqish","Разработать","Build"],
  proposal:["Taklif","Предложение","Proposal"], contract:["Shartnoma","Договор","Contract"], payment:["To‘lov","Платёж","Payment"],
  delivery:["Mijozga yetkazish","Передача клиенту","Customer delivery"], github:["GitHub’ga yuklash","Отправка на GitHub","Publish to GitHub"],
  deploy:["Deploy","Развёртывание","Deploy"], response:["Mijozga javob","Ответ клиенту","Customer reply"],
  download:["ZIP yuklab olish","Скачать ZIP","Download ZIP"], configured:["Sozlangan","Настроено","Configured"],
  missing:["Sozlanmagan","Не настроено","Unconfigured"], pending:["Kutilmoqda","Ожидает","Pending"],
  limit:["Kunlik limit","Дневной лимит","Daily limit"], reserved:["Zaxira","Резерв","Reserved"],
  settled:["Hisoblangan","Учтено","Settled"], ok:["Saqlandi","Сохранено","Saved"], hours:["soat","ч","hours"],
  confirmStop:["Faol va navbatdagi vazifalar to‘xtatilsinmi?","Остановить текущие и ожидающие задачи?","Stop active and queued tasks?"],
  requirements:["Talablar","Требования","Requirements"], questions:["Savollar","Вопросы","Questions"],
  risks:["Xavflar","Риски","Risks"], assumptions:["Taxminlar","Допущения","Assumptions"],
  queued:["Navbatda","В очереди","Queued"], failed:["Xato","Ошибка","Failed"], done:["Bajarildi","Готово","Done"],
  cancelled:["Bekor qilingan","Отменено","Cancelled"], interrupted:["Uzilgan","Прервано","Interrupted"],
  offline:["Worker aloqasi yo‘q","Воркер недоступен","Worker offline"], branch:["Branch nomi","Имя ветки","Branch name"],
  previous:["Oldingi","Назад","Previous"], next:["Keyingi","Далее","Next"],
};

const $ = (id) => document.getElementById(id);
const lang = $("language");
lang.value = localStorage.getItem("nuqta-language") || "uz";
const t = (key) => labels[key]?.[["uz", "ru", "en"].indexOf(lang.value)] || key;
const number = (n) => new Intl.NumberFormat({uz:"uz-UZ",ru:"ru-RU",en:"en-US"}[lang.value]).format(n);
let latest, selected, feedbackTimer, page = 1;

function node(tag, text, className) {
  const element = document.createElement(tag);
  if (text !== undefined) element.textContent = text;
  if (className) element.className = className;
  return element;
}

function fill(id, items) {
  $(id).replaceChildren(...(items.length ? items : [node("p",t("empty"),"muted")]));
}

function row(left, right) {
  const el = node("div",undefined,"row");
  el.append(typeof left === "string" ? node("span",left,"row-text") : left);
  if (right !== undefined) el.append(typeof right === "string" ? node("span",right,"chip") : right);
  return el;
}

function button(label, fn, cls) {
  const el = node("button",t(label),cls);
  el.type = "button";
  el.addEventListener("click",fn);
  return el;
}

function details(label, value) {
  const el = node("details");
  el.append(node("summary",t(label)),node("pre",value));
  return el;
}

function feedback(message, isError = false) {
  const el = $("feedback");
  el.className = isError ? "error" : "";
  el.textContent = message;
  el.hidden = false;
  clearTimeout(feedbackTimer);
  feedbackTimer = setTimeout(() => { el.hidden = true; }, 5000);
}

function endpoint(path) { return "./index.php?r=" + encodeURIComponent(path); }

async function api(path, data) {
  const options = data === undefined ? {} : {
    method:"POST", headers:{"Content-Type":"application/json","X-NUQTA":"1"}, body:JSON.stringify(data),
  };
  const res = await fetch(endpoint(path), options);
  if (!res.ok) {
    const error = await res.json().catch(() => ({}));
    throw new Error(typeof error.detail === "string" ? error.detail : "HTTP " + res.status);
  }
  return res.json();
}

async function refresh() {
  const askedPage = page;
  const dashboard = await api("/api/dashboard?page="+askedPage);
  if (askedPage === page) { latest = dashboard; render(); }
}

async function change(path, data, after) {
  try {
    const result = await api(path,data);
    if (after) await after(result);
    await refresh();
    feedback(t("ok"));
  } catch (error) { feedback(error.message,true); }
}

function render() {
  const d = latest;
  if (!d) return;
  const counts = Object.fromEntries(d.counts.map((p) => [p.state,p.total]));
  const totals = Object.fromEntries(d.ledger.map((p) => [p.direction,p.total]));
  const finished = (counts.built || 0) + (counts.delivered || 0);
  const active = Object.values(counts).reduce((a,b) => a+b,0) - finished;
  $("system-state").textContent = t(d.paused ? "paused" : (d.worker_online ? "running" : "offline"));
  $("system-state").classList.toggle("off",d.paused || !d.worker_online);
  $("resume").hidden = !d.paused;
  $("stop").hidden = d.paused;
  fill("stats",[[t("active"),active],[t("completed"),finished],
    [t("pending"),d.pending_count],[t("income"),number(totals.income || 0)+" UZS"]].map(([label,value]) => {
    const el = node("article",undefined,"stat"); el.append(node("span",label),node("strong",value)); return el;
  }));
  const projectRows = d.projects.map((p) => row(button("#"+p.id+" "+p.title,() => openProject(p.id,true)),t(p.state)));
  if (d.page > 1 || d.has_next_page) {
    const pages = node("div",undefined,"actions");
    const go = (number) => { page = number; refresh().catch((error) => feedback(error.message,true)); };
    if (d.page > 1) pages.append(button("previous",() => go(d.page - 1)));
    if (d.has_next_page) pages.append(button("next",() => go(d.page + 1)));
    projectRows.push(row("#"+d.page,pages));
  }
  fill("project-list",projectRows);
  fill("approvals",d.approvals.map((a) => {
    const payload = JSON.parse(a.payload);
    const view = node("div",undefined,"row-text");
    const text = Object.entries(payload).map(([key,value]) => key + " " +
      (typeof value === "object" ? JSON.stringify(value,null,2) : value)).join("\n");
    view.append(node("strong","#"+a.id+" · #"+a.project+" · "+t(a.action)+" · "+t(a.status)),node("pre",text));
    const actions = node("div",undefined,"actions");
    const choices = a.status === "pending" ? ["approve","reject"] : (a.task ? [] : ["complete"]);
    choices.forEach((decision) => actions.append(button(decision,() => change("/api/approvals/"+a.id,{decision},
      () => selected && openProject(selected.id)))));
    return row(view,actions);
  }));
  fill("ledger",[row(t("income"),number(totals.income || 0)+" UZS"),
    row(t("expense"),number(totals.expense || 0)+" UZS"),
    ...d.expenses.map((x) => row(t(x.direction)+" · "+x.note,number(x.amount)+" UZS"))]);
  fill("usage",[row(t("limit"),"$"+(d.daily_limit/1e6).toFixed(3)),
    ...d.usage.map((u) => row(u.model+" · "+u.calls+" · "+t(u.status)+" · "+
      (u.input_tokens ?? 0)+" → "+(u.output_tokens ?? 0)+" tokens","$"+(u.micro_usd/1e6).toFixed(4)))]);
  fill("metrics",["cpu","ram","disk"].map((key) => {
    const el = node("div");
    if (d.metrics[key] === null) {
      el.append(row(key.toUpperCase(), "ispmanager"));
      return el;
    }
    const meter = node("meter");
    meter.min = 0; meter.max = 100; meter.value = d.metrics[key]; meter.setAttribute("aria-label",key.toUpperCase());
    const size = key === "disk" ? " · "+number(d.metrics.disk_free_mb)+" MB" : key === "ram" ? " · "+number(d.metrics.ram_mb)+" MB" : "";
    el.append(row(key.toUpperCase(),d.metrics[key]+"%"+size),meter);
    return el;
  }));
  fill("integrations",Object.entries(d.integrations).map(([name,value]) => row(name,t(value ? "configured" : "missing"))));
  fill("tasks",d.tasks.map((x) => row("#"+x.project+" · "+t(x.action)+" · "+x.detail,t(x.status))));
  fill("audit",d.audit.map((x) => row(x.created+" UTC · "+x.actor+" · "+x.event+" · "+x.detail,x.project ? "#"+x.project : "—")));
}

function renderProject() {
  const p = selected, el = $("detail");
  if (!p) return;
  const path = "/api/projects/"+p.id;
  const actions = node("div",undefined,"actions");
  const request = (action, promptLabel) => {
    let value = "";
    if (promptLabel) {
      value = window.prompt(t(promptLabel),action === "github" ? (p.branch || "main") : "");
      if (!value) return;
    }
    change(path+"/approvals",{action,note:value,branch:value || "main",language:lang.value});
  };
  el.replaceChildren(node("h2","#"+p.id+" · "+p.title),details("brief",p.description));
  if (p.analysis) {
    const a = p.analysis, e = a.estimate;
    el.append(node("p",number(e.hours_min)+"–"+number(e.hours_max)+" "+t("hours")+" · "+
      number(e.uzs_min)+"–"+number(e.uzs_max)+" UZS"));
    for (const key of ["requirements","questions","risks"]) el.append(details(key,a[key].join("\n")));
    el.append(details("assumptions",e.assumptions.join("\n")),
      details("proposal",a.proposal[lang.value]),details("response",a.response[lang.value]));
  }
  if (["new","analyzed"].includes(p.state)) actions.append(button("analyze",() => change(path+"/tasks/analyze",{})));
  if (p.state === "analyzed") actions.append(button("proposal",() => request("proposal")));
  if (["approved","built"].includes(p.state)) actions.append(button("build",() => change(path+"/tasks/build",{})));
  if (["approved","built","delivered"].includes(p.state))
    for (const action of ["contract","payment"]) actions.append(button(action,() => request(action,"note")));
  if (p.state === "built") {
    actions.append(button("github",() => request("github","branch")),button("delivery",() => request("delivery","note")));
    if (p.commit_sha) actions.append(button("deploy",() => request("deploy")));
  }
  if (p.archive) {
    const link = node("a",t("download"),"primary");
    link.href = endpoint(path+"/files"); actions.append(link);
  }
  el.append(actions);
  el.hidden = false;
}

async function openProject(id, scroll = false) {
  try {
    selected = await api("/api/projects/"+id);
    renderProject();
    if (scroll) $("detail").scrollIntoView();
  } catch (error) { feedback(error.message,true); }
}

function translate() {
  document.documentElement.lang = lang.value;
  document.querySelectorAll("[data-t]").forEach((el) => { el.textContent = t(el.dataset.t); });
  render(); renderProject();
}

lang.addEventListener("change",() => { localStorage.setItem("nuqta-language",lang.value); translate(); });
$("stop").addEventListener("click",() => { if (confirm(t("confirmStop"))) change("/api/control/stop",{}); });
$("resume").addEventListener("click",() => change("/api/control/resume",{}));
$("job-form").addEventListener("submit",(event) => {
  event.preventDefault();
  const form = event.currentTarget;
  change("/api/projects",Object.fromEntries(new FormData(form)),async ({id}) => { page = 1; form.reset(); await openProject(id,true); });
});
$("money-form").addEventListener("submit",(event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const data = Object.fromEntries(new FormData(form));
  data.amount = Number(data.amount);
  change("/api/ledger",data,() => form.reset());
});
translate();
refresh().catch((error) => feedback(error.message,true));
setInterval(async () => {
  try {
    await refresh();
    const next = selected && latest.projects.find((p) => p.id === selected.id);
    if (next && (next.state !== selected.state || next.commit_sha !== selected.commit_sha || next.archive !== selected.archive))
      await openProject(next.id);
  } catch (error) { feedback(error.message,true); }
},10000);
