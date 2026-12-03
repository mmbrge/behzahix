/* ==========================================================================
   BEHIX — payment result page. The gateway sends the customer here (signed link
   ?pid=&sig=): a receipt when the payment went through; when it did not, the
   reason to relax (money comes back by itself) and a one-tap retry with the same
   or another method.
   ========================================================================== */
window.BX.ready.then(function () {
  "use strict";
  const BX = window.BX;
  const { esc, icon, faDigits, toast } = BX;
  const root = document.getElementById("pr-root");
  const qs = new URLSearchParams(location.search);
  const pid = qs.get("pid") || "", sig = qs.get("sig") || "";
  const money = (n) => faDigits(Math.round(n).toLocaleString("en-US"));
  const when = (t) => new Intl.DateTimeFormat("fa-IR", { dateStyle: "medium", timeStyle: "short" }).format(new Date(t));
  const KIND_ICON = { gateway: "shield", bnpl: "calendar", test: "wrench" };
  const KIND_HINT = { gateway: "پرداخت نقدی", bnpl: "قسطی / اعتباری", test: "آزمایشی" };

  const SVG = {
    ok: '<svg viewBox="0 0 24 24" aria-hidden="true"><path class="pr-draw" d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
    bad: '<svg viewBox="0 0 24 24" aria-hidden="true"><path class="pr-draw" d="M6 6l12 12M18 6L6 18"/></svg>',
    wait: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path class="pr-draw" d="M12 7v5l3 2"/></svg>',
  };

  function fail(msg) {
    root.innerHTML = `<div class="card pr-card pr--bad"><div class="pr-head"><div class="pr-ring">${SVG.bad}</div>
      <h1 class="pr-title">پیوند پرداخت معتبر نیست</h1><p class="pr-sub">${esc(msg || "این صفحه فقط پس از بازگشت از درگاه پرداخت قابل مشاهده است.")}</p></div>
      <div class="pr-body"><div class="pr-actions"><a class="btn btn-primary" href="dashboard.html">${icon("home")} پنل کاربری</a><a class="btn btn-ghost" href="index.html">صفحه اصلی</a></div></div></div>`;
  }
  async function load() {
    if (!pid || !sig) return fail();
    let r;
    try {
      const res = await fetch(`api/index.php?r=pay.result&pid=${encodeURIComponent(pid)}&sig=${encodeURIComponent(sig)}`, { credentials: "same-origin" });
      r = await res.json();
      if (!res.ok || r.error) return fail(r.message);
    } catch (e) { return fail("اتصال به سرور برقرار نشد؛ اینترنت خود را بررسی کنید."); }
    render(r);
  }

  function confetti(box) {
    const colors = ["#4ade80", "#ffa24a", "#ff7a1a", "#60a5fa", "#f472b6"];
    box.insertAdjacentHTML("afterbegin", `<div class="pr-conf" aria-hidden="true">${Array.from({ length: 26 }, () =>
      `<i style="left:${Math.random() * 100}%;background:${colors[Math.floor(Math.random() * colors.length)]};animation-delay:${(Math.random() * 0.9).toFixed(2)}s"></i>`).join("")}</div>`);
  }
  const loginHref = () => `auth.html?next=${encodeURIComponent(location.pathname.split("/").pop() + location.search)}`;

  function render(r) {
    const ok = r.status === "paid", bad = r.status === "failed";
    const tone = ok ? "ok" : bad ? "bad" : "wait";
    const title = ok ? "پرداخت با موفقیت انجام شد" : bad ? "پرداخت انجام نشد" : "پرداخت در حال بررسی است";
    const sub = ok
      ? ({ studio: "خرید شما ثبت شد و در بخش «ساخته‌های من» قابل مشاهده است.", order: "سفارش شما پرداخت شد و برای طراح ارسال می‌شود.", cart: "فایل‌های خریداری‌شده در بخش دانلودها آماده است.", charge: "مبلغ به کیف پول شما اضافه شد.", pro: "اشتراک شما فعال شد." }[r.purpose] || "پرداخت شما ثبت شد.")
      : bad ? "اگر مبلغی از حساب شما کسر شده باشد، به‌صورت خودکار توسط بانک یا درگاه به حساب شما برمی‌گردد؛ نیازی به اقدام نیست."
      : "نتیجه پرداخت هنوز نهایی نشده است. چند لحظه بعد صفحه را تازه‌سازی کنید یا دوباره پرداخت کنید.";
    const row = (k, v, cls = "") => (v ? `<div><dt>${k}</dt><dd class="${cls}">${v}</dd></div>` : "");
    const list = `<dl class="pr-list">
      ${row("وضعیت", `<span class="pr-chip">${icon(ok ? "check-circle" : bad ? "x-circle" : "clock")} ${esc(r.statusLabel)}</span>`)}
      ${row("بابت", esc(r.purposeTitle))}
      ${row("شرح", esc(r.desc && r.desc !== r.purposeTitle ? r.desc : ""))}
      ${row("روش پرداخت", `${esc(r.driverLabel)} <small class="muted">· ${KIND_HINT[r.kind] || ""}</small>`)}
      ${r.fee ? row("کارمزد", `${money(r.fee)} تومان`) : ""}
      ${row("کد پیگیری", r.refId ? `<button type="button" class="btn-link" data-copy="${esc(r.refId)}" title="کپی">${esc(r.refId)} ${icon("copy")}</button>` : "", "ltr")}
      ${row("شماره پرداخت", faDigits(r.id))}
      ${row("زمان", esc(when(r.at)))}
    </dl>`;

    let actions = "", methods = "";
    if (ok) {
      actions = `<div class="pr-actions">${r.loggedIn || r.mine ? `<a class="btn btn-primary" href="${esc(r.next)}">${icon("arrow")} ${esc(r.nextLabel)}</a>` : `<a class="btn btn-primary" href="${esc(loginHref())}">${icon("user")} ورود به حساب</a>`}
        <a class="btn btn-ghost" href="index.html">${icon("home")} صفحه اصلی</a></div>`;
    } else if (!r.mine) {
      actions = `<div class="pr-actions"><a class="btn btn-primary" href="${esc(loginHref())}">${icon("user")} ورود و پرداخت دوباره</a></div>
        <p class="pr-note">برای پرداخت دوباره با حسابی که این خرید را شروع کرده‌اید وارد شوید.</p>`;
    } else {
      const same = r.methods.find((m) => m.same);
      const others = r.methods.filter((m) => !m.same);
      actions = `<div class="pr-actions">${same ? `<button type="button" class="btn btn-primary" data-retry="${esc(same.id)}">${icon("refresh")} تلاش دوباره با ${esc(same.label)}</button>` : ""}
        <a class="btn btn-ghost" href="${esc(r.next)}">${icon("arrow")} ${esc(r.nextLabel)}</a></div>`;
      if (others.length || (!same && r.methods.length)) {
        const list2 = same ? others : r.methods;
        methods = `<section class="pr-sec"><h3>پرداخت با روش دیگر</h3><p>همین خرید را می‌توانید با یکی از روش‌های زیر انجام دهید.</p>
          <div class="pr-methods">${list2.map((m) => `<button type="button" class="pr-method" data-retry="${esc(m.id)}">${icon(KIND_ICON[m.kind] || "wallet")}<span>${esc(m.label)}<small>${KIND_HINT[m.kind] || ""}</small></span></button>`).join("")}</div></section>`;
      } else if (!r.methods.length) {
        methods = `<p class="pr-note">در حال حاضر روش پرداخت فعالی برای این خرید وجود ندارد؛ لطفاً با پشتیبانی تماس بگیرید.</p>`;
      }
      if (r.kind === "bnpl") methods += `<p class="pr-note">اگر پرداخت اقساطی تأیید نشد، می‌توانید با یک درگاه نقدی یا از موجودی کیف پول پرداخت کنید.</p>`;
    }

    root.innerHTML = `<article class="card pr-card pr--${tone}">
      <header class="pr-head"><div class="pr-ring">${SVG[tone]}</div>
        <h1 class="pr-title">${title}</h1><p class="pr-sub">${esc(sub)}</p>
        <div class="pr-amount">${money(r.amount)}<small>تومان</small></div></header>
      <div class="pr-body">${list}${actions}${methods}</div>
      <footer class="pr-foot">${icon("lock")} پرداخت شما از طریق درگاه امن انجام می‌شود</footer></article>`;
    if (ok) confetti(root.querySelector(".pr-head"));
  }

  root.addEventListener("click", async (e) => {
    const c = e.target.closest("[data-copy]");
    if (c) { try { await navigator.clipboard.writeText(c.dataset.copy); toast("کد پیگیری کپی شد.", "ok"); } catch (x) { /* clipboard blocked */ } return; }
    const b = e.target.closest("[data-retry]");
    if (!b) return;
    b.classList.add("is-busy", "is-loading");
    try {
      const r = await BX.api("a.pay.retry", { pid, method: b.dataset.retry });
      if (r.redirect) { location.href = r.redirect; return; }
      toast("پرداخت آغاز نشد؛ دوباره تلاش کنید.", "bad");
    } catch (err) { toast(err.message, err.status === 401 ? "info" : "bad"); if (err.status === 401) location.href = loginHref(); }
    b.classList.remove("is-busy", "is-loading");
  });
  load();
});
