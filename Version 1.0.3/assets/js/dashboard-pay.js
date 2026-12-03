/* ==========================================================================
   BEHIX — admin «پرداخت‌ها»: every payment (online gateway, installment,
   wallet) with filters by method / status / purpose / date, totals per
   method and an Excel export of the filtered list.
   ========================================================================== */
(function () {
  "use strict";
  const BX = window.BX;
  const BXD = window.BXD;
  const { icon, esc, faDigits, ago, toman } = BX;
  const PS = { kind: "", status: "", purpose: "", driver: "", q: "", from: "", to: "", page: 1 };
  let META = null;
  let busy = 0;

  BXD.routes.payments = () => `<div data-pay-panel><div class="card box skeleton" style="height:360px"></div></div>`;

  const KIND_TONE = { bnpl: "warn", gateway: "info", wallet: "ok", test: "" };
  const STATUS_TONE = { paid: "ok", failed: "bad", pending: "warn" };
  const num = (n) => faDigits(Math.round(n || 0).toLocaleString("en-US"));

  function shell(el) {
    el.innerHTML = `<div class="dash-grid">
      <div class="tiles" data-pay-tiles></div>
      <section class="card box"><div class="box-head"><h2>${icon("wallet")}فهرست پرداخت‌ها</h2>
        <div class="box-actions"><button class="btn btn-primary btn-sm" data-pay="export">${icon("download")} خروجی Excel</button></div></div>
        <div class="seg" data-pay-kinds></div>
        <div class="pay-filters" data-pay-filters>
          <select class="input" data-pf="status" aria-label="وضعیت"></select>
          <select class="input" data-pf="purpose" aria-label="بابت"></select>
          <select class="input" data-pf="driver" aria-label="درگاه"></select>
          <label class="pf-date">از <input class="input" type="date" data-pf="from" dir="ltr"></label>
          <label class="pf-date">تا <input class="input" type="date" data-pf="to" dir="ltr"></label>
          <label class="search">${icon("search")}<input class="input" data-pf="q" placeholder="نام، موبایل، کد پیگیری یا شناسه" value="${esc(PS.q)}"></label>
        </div>
        <div data-pay-list class="mt-2"></div></section>
      <section class="card box" data-pay-drivers></section>
    </div>`;
    el.addEventListener("click", onClick);
    el.addEventListener("change", onChange);
    let t = null;
    el.addEventListener("input", (e) => { if (e.target.dataset.pf === "q") { clearTimeout(t); t = setTimeout(() => { PS.q = e.target.value.trim(); PS.page = 1; fetchList(); }, 350); } });
  }
  function onChange(e) {
    const k = e.target.dataset.pf;
    if (!k || k === "q") return;
    PS[k] = e.target.value; PS.page = 1;
    if (k === "driver") { /* keep */ }
    fetchList();
  }
  function onClick(e) {
    const kb = e.target.closest("[data-pk]");
    if (kb) { PS.kind = kb.dataset.pk; PS.driver = ""; PS.page = 1; fetchList(); return; }
    const pg = e.target.closest("[data-pg]");
    if (pg) { PS.page = Number(pg.dataset.pg); fetchList(); return; }
    if (e.target.closest("[data-pay='export']")) exportXlsx(e.target.closest("button"));
  }

  const opts = (list, cur, all) => `<option value="">${all}</option>${list.map(([v, l]) => `<option value="${esc(v)}" ${v === cur ? "selected" : ""}>${esc(l)}</option>`).join("")}`;

  function paint(el, r) {
    META = r;
    const s = r.stats, bk = s.byKind;
    const tile = BXD.ui.tile;
    el.querySelector("[data-pay-tiles]").innerHTML =
      tile("کل پرداخت‌های موفق", toman(s.paidSum), "trend", `${faDigits(s.paidN)} پرداخت${s.feeSum ? ` · کارمزد ${toman(s.feeSum)}` : ""}`) +
      tile("پرداخت قسطی / اعتباری", toman(bk.bnpl.sum), "calendar", `${faDigits(bk.bnpl.n)} پرداخت · ${faDigits(bk.bnpl.failed)} ناموفق`) +
      tile("درگاه نقدی", toman(bk.gateway.sum), "shield", `${faDigits(bk.gateway.n)} پرداخت · ${faDigits(bk.gateway.failed)} ناموفق`) +
      tile("کیف پول", toman(bk.wallet.sum), "wallet", `${faDigits(bk.wallet.n)} خرید`) +
      tile("ناموفق / در انتظار", faDigits(s.failedN + s.pendingN), "x-circle", `${faDigits(s.failedN)} ناموفق · ${faDigits(s.pendingN)} در انتظار`);
    // kind switch (counts follow the current filters)
    const items = [["", "همه", s.paidN], ...Object.entries(r.kinds).map(([k, l]) => [k, l, bk[k].n])];
    el.querySelector("[data-pay-kinds]").innerHTML = items.map(([v, l, n]) => `<button type="button" class="${v === PS.kind ? "is-active" : ""}" data-pk="${v}">${esc(l)}<span class="n">${faDigits(n)}</span></button>`).join("");
    const f = el.querySelector("[data-pay-filters]");
    const set = (k, html) => { const x = f.querySelector(`[data-pf="${k}"]`); if (x && document.activeElement !== x) x.innerHTML = html; };
    set("status", opts(Object.entries(r.statuses), PS.status, "همه وضعیت‌ها"));
    set("purpose", opts(Object.entries(r.purposes), PS.purpose, "همه بخش‌ها"));
    set("driver", opts(r.drivers.filter((d) => !PS.kind || d.kind === PS.kind).map((d) => [d.id, d.label]), PS.driver, "همه درگاه‌ها"));
    for (const k of ["from", "to"]) { const x = f.querySelector(`[data-pf="${k}"]`); if (x && x.value !== PS[k]) x.value = PS[k]; }
    // list
    const rows = r.rows.map((p) => `<tr>
      <td><b dir="ltr">${esc(p.key)}</b></td>
      <td>${BX.date(p.at)}<br><small class="muted">${ago(p.at)}</small></td>
      <td>${esc(p.user)}<br><small class="muted" dir="ltr">${faDigits(p.phone)}</small></td>
      <td><b>${esc(p.purposeTitle)}</b><br><small class="muted">${esc(p.desc)}</small></td>
      <td>${esc(p.driverLabel)}<br><span class="badge ${KIND_TONE[p.kind] ? `badge--${KIND_TONE[p.kind]}` : ""}">${esc(p.kindLabel)}</span></td>
      <td>${toman(p.amount)}${p.fee ? `<br><small class="muted">کارمزد ${toman(p.fee)}</small>` : ""}</td>
      <td><span class="badge badge--${STATUS_TONE[p.status] || "info"}">${esc(p.statusLabel)}</span>${p.refId ? `<br><small class="muted" dir="ltr">${esc(p.refId)}</small>` : ""}</td></tr>`);
    const pager = r.pages > 1 ? `<div class="pager">${r.page > 1 ? `<button class="btn btn-ghost btn-xs" data-pg="${r.page - 1}">قبلی</button>` : ""}<span class="muted small">صفحه ${faDigits(r.page)} از ${faDigits(r.pages)} · ${faDigits(r.total)} مورد</span>${r.page < r.pages ? `<button class="btn btn-ghost btn-xs" data-pg="${r.page + 1}">بعدی</button>` : ""}</div>` : `<p class="muted small mt-1">${faDigits(r.total)} مورد${r.capped ? " (حداکثر ۲۰٬۰۰۰ مورد اخیر)" : ""}</p>`;
    el.querySelector("[data-pay-list]").innerHTML = (rows.length ? `<div class="table-wrap"><table class="table"><thead><tr>${["شناسه", "زمان", "کاربر", "بابت و شرح", "روش پرداخت", "مبلغ", "وضعیت"].map((c) => `<th>${c}</th>`).join("")}</tr></thead><tbody>${rows.join("")}</tbody></table></div>` : `<div class="empty">${icon("inbox")}<p>پرداختی با این فیلترها پیدا نشد.</p></div>`) + pager;
    // totals per method
    const dr = Object.values(s.byDriver).sort((a, b) => b.sum - a.sum);
    el.querySelector("[data-pay-drivers]").innerHTML = `<div class="box-head"><h2>${icon("chart")}جمع به تفکیک روش پرداخت</h2></div>` + (dr.length ? `<div class="table-wrap"><table class="table"><thead><tr><th>روش</th><th>نوع</th><th>تعداد</th><th>جمع مبلغ</th></tr></thead><tbody>${dr.map((d) => `<tr><td>${esc(d.label)}</td><td>${esc(r.kinds[d.kind] || "")}</td><td>${faDigits(d.n)}</td><td>${toman(d.sum)}</td></tr>`).join("")}</tbody></table></div>` : `<div class="empty">${icon("inbox")}<p>هنوز پرداخت موفقی ثبت نشده.</p></div>`);
    BXD.labelTables?.(el);
  }
  async function fetchList() {
    const el = document.querySelector("[data-pay-panel]");
    if (!el) return;
    const my = ++busy;
    try {
      const r = await BX.api("a.pay.list", { ...PS });
      if (my === busy) paint(el, r);
    } catch (e) { if (my === busy) el.querySelector("[data-pay-list]").innerHTML = `<div class="empty">${icon("info")}<p>${esc(e.message)}</p></div>`; }
  }
  async function exportXlsx(btn) {
    btn.classList.add("is-loading");
    try {
      const res = await fetch("api/index.php?r=a.pay.export", { method: "POST", credentials: "same-origin", headers: { "X-CSRF": BX.csrf(), "Content-Type": "application/json" }, body: JSON.stringify({ ...PS }) });
      if (!res.ok || (res.headers.get("Content-Type") || "").includes("json")) { let j = null; try { j = await res.json(); } catch (e) { /* not json */ } throw new Error(j?.message || "ساخت فایل Excel ناموفق بود."); }
      const m = (res.headers.get("Content-Disposition") || "").match(/filename\*=UTF-8''([^;]+)/i);
      const a = document.createElement("a"); a.href = URL.createObjectURL(await res.blob()); a.download = m ? decodeURIComponent(m[1]) : "payments.xlsx";
      document.body.appendChild(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
      BX.toast("فایل Excel دانلود شد.", "ok");
    } catch (err) { BX.toast(err.message, "bad"); }
    btn.classList.remove("is-loading");
  }
  const prevAfter = BXD.afterRender;
  BXD.afterRender = (view, id, param) => {
    if (prevAfter) prevAfter(view, id, param);
    const el = view.querySelector("[data-pay-panel]");
    if (el) { shell(el); fetchList(); }
  };
})();
