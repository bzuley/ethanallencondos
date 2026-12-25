// Shared scripts: menu, search, and renderers for the data files in /data.
// All data is inserted as text (escaped), never as raw HTML.
{
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  // Vermont statute citations ("§ 1-204") link to the Legislature's site, as build.mjs does for pages.
  const statutes = (h) => /§/.test(h) ? h.replace(/(?<![\d\w.-])([1-6])-(\d{3})(?![\d\w])/g, (m, a, n) => `<a class="statute" href="https://legislature.vermont.gov/statutes/section/27A/00${a}/00${n}" target="_blank" rel="noopener">${m}</a>`) : h;
  const $ = (id) => document.getElementById(id);
  const getJSON = (p) => {
    // Give up after 15 seconds so a stalled request shows an error, not "Loading…" forever.
    const ctl = new AbortController(), t = setTimeout(() => ctl.abort(), 15000);
    return fetch(p, { cache: "no-cache", credentials: "same-origin", signal: ctl.signal })
      .then((r) => { if (!r.ok) throw new Error(p); return r.json(); })
      .finally(() => clearTimeout(t));
  };
  const money = (n) => n == null ? "—" : "$" + Number(n).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  // Dates in data files are YYYY-MM-DD; parse as local dates, not UTC.
  const parse = (d) => { const [y, m, dd] = String(d).split("-").map(Number); return new Date(y, (m || 1) - 1, dd || 1); };
  const fmt = (d) => d ? parse(d).toLocaleDateString("en-US", { year: "numeric", month: "short", day: d.length > 7 ? "numeric" : undefined }) : "Date not recorded";
  const todayStr = () => { const t = new Date(); return `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, "0")}-${String(t.getDate()).padStart(2, "0")}`; };
  const fail = (el) => { if (el) el.innerHTML = `<p class="load-error" role="alert">This section is temporarily unavailable. Please contact <a href="mailto:admin@ethanallencondos.org">admin@ethanallencondos.org</a>.</p>`; };

  // Slide-out menu (drawer) from the left.
  const btn = $("menuBtn"), drawer = $("drawer"), scrim = $("scrim");
  if (drawer) drawer.inert = true;
  // The menu's selector is one pill that glides between items. It rests on the current page.
  const pill = document.createElement("span"), ITEMS = "#siteNav a, #siteNav summary, .acct-item";
  let pillAt = null, pillPos = "";
  pill.className = "nav-glide";
  drawer?.append(pill);
  const spot = (el) => {
    const r = el.getBoundingClientRect(), d = drawer.getBoundingClientRect();
    return [r.left - d.left, r.top - d.top + drawer.scrollTop, r.width, r.height].map(Math.round).join();
  };
  const glideTo = (el, move = true) => {
    // A page inside a closed topic is shown by its topic.
    const topic = el?.closest("details:not([open])");
    if (topic) el = topic.querySelector("summary");
    pillAt = el || null;
    pill.classList.toggle("move", move && pill.classList.contains("on"));
    pill.classList.toggle("on", !!el);
    if (!el) { pillPos = ""; return; }
    pillPos = spot(el);
    const [x, y, w, h] = pillPos.split(",");
    pill.style.cssText = `transform:translate(${x}px,${y}px);width:${w}px;height:${h}px`;
  };
  if (drawer) {
    let going = false; // a page is being opened
    const current = () => drawer.querySelector('[aria-current="page"]');
    drawer.addEventListener("pointerover", (e) => { const el = !going && e.pointerType === "mouse" && e.target.closest(ITEMS); if (el && el !== pillAt) glideTo(el); });
    drawer.addEventListener("pointerleave", (e) => { if (e.pointerType === "mouse" && !going) glideTo(current()); });
    drawer.addEventListener("focusin", (e) => { if (e.target.matches(ITEMS) && e.target.matches(":focus-visible")) glideTo(e.target); });
    const still = () => matchMedia("(prefers-reduced-motion: reduce)").matches, wait = (ms) => new Promise((r) => setTimeout(r, ms));
    // The page behind the menu switches to the item the pill is on. It is a picture of that page (its HTML, no scripts);
    // the real page loads once the choice is made.
    const pages = new Map(), own = document.querySelector("main"), ownClass = document.body.className;
    let shown = null, shownFor = "", ask = 0, ownY = 0;
    const samePage = (href) => new URL(href).pathname === location.pathname;
    const getPage = (href) => {
      const key = href.split("#")[0];
      if (!pages.has(key)) pages.set(key, fetch(key, { credentials: "same-origin" }).then(async (r) => {
        const doc = r.ok && new DOMParser().parseFromString(await r.text(), "text/html"), main = doc && doc.querySelector("main");
        // The sign-in page has no menu, so a page without one isn't the page asked for.
        if (!main || !doc.getElementById("drawer")) return null;
        main.querySelectorAll("script").forEach((n) => n.remove());
        ["src", "srcset"].forEach((k) => main.querySelectorAll(`[${k}]`).forEach((n) => { const v = n.getAttribute(k); if (!v.includes(",")) n.setAttribute(k, new URL(v, r.url).href); }));
        const phone = main.querySelector("#phoneOnly"); if (phone) phone.hidden = !/iPhone|iPod|Android.*Mobile/.test(navigator.userAgent);
        return { main, cls: doc.body.className };
      }).catch(() => null));
      return pages.get(key);
    };
    const setClass = (cls) => { document.body.className = [cls, ...["menu-open", "sliding"].filter((c) => document.body.classList.contains(c))].join(" "); };
    const showOwn = () => {
      ask++;
      if (!shown) return;
      shown.remove(); shown = null; shownFor = "";
      own.style.display = ""; setClass(ownClass);
      document.documentElement.classList.remove("no-enter");
      scrollTo({ top: ownY, behavior: "instant" });
    };
    // Resolves to true when the page is on screen behind the menu.
    const show = async (el) => {
      if (!own || !el?.href || el.target || new URL(el.href).origin !== location.origin || samePage(el.href)) { showOwn(); return !!el?.href && samePage(el.href); }
      if (shownFor === el.href) return true;
      const mine = ++ask, page = await getPage(el.href);
      if (mine !== ask) return false;
      if (!page) { showOwn(); return false; }
      if (!shown) ownY = scrollY;
      shown?.remove();
      shown = document.importNode(page.main, true);
      shown.classList.add("page-peek"); shown.inert = true; shownFor = el.href;
      document.documentElement.classList.add("no-enter");
      own.style.display = "none"; own.after(shown); setClass(page.cls);
      const to = el.hash && shown.querySelector("#" + CSS.escape(el.hash.slice(1)));
      if (to) to.scrollIntoView({ behavior: "instant" }); else scrollTo({ top: 0, behavior: "instant" });
      return true;
    };
    // Opens an item: the page switches behind the menu, then the menu slides away to show it. A tap gives the pill time to arrive first.
    const go = async (el, pause) => {
      going = true;
      document.body.classList.add("sliding");
      glideTo(el);
      const [ready] = await Promise.all([Promise.race([show(el), wait(600)]), wait(pause)]);
      if (ready) {
        setMenu(false);
        try { sessionStorage.setItem("slid", "1"); } catch (e) {}
        await wait(300);
      }
      location.href = el.href;
      if (samePage(el.href)) { going = false; document.body.classList.remove("sliding"); }
    };
    drawer.addEventListener("click", (e) => {
      const el = e.target.closest(ITEMS);
      if (!el) return;
      if (going) { e.preventDefault(); return; }
      glideTo(el);
      // Links that open elsewhere, and reduced motion, go at once.
      if (!el.href || el.target || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || still()) return;
      e.preventDefault();
      go(el, 240);
    });
    // Press and slide: the pill follows the finger, and letting go opens the item it is on. A drag starts at once on the
    // pill, or after a short hold on any other item, so ordinary swipes still scroll the menu. Sign out is never a target.
    let press = null;
    const targets = () => [...drawer.querySelectorAll(ITEMS)].filter((n) => !n.matches(".signout") && n.offsetHeight && !(n.closest("details:not([open])") && !n.matches("summary")));
    const slide = () => {
      if (!press?.on) return;
      const d = drawer.getBoundingClientRect(), all = targets();
      const edge = press.y < d.top + 56 ? -6 : press.y > innerHeight - 56 ? 6 : 0;
      if (edge) drawer.scrollTop += edge;
      const mid = (n) => { const r = n.getBoundingClientRect(); return r.top + r.height / 2; };
      const near = all.reduce((a, n) => Math.abs(mid(n) - press.y) < Math.abs(mid(a) - press.y) ? n : a);
      const [x, , w, h] = spot(near).split(","), y = Math.min(Math.max(press.y, mid(all[0])), mid(all[all.length - 1])) - d.top + drawer.scrollTop - h / 2;
      if (near !== pillAt) {
        // Switch the page once the pill has rested on an item for a moment, not for every item it passes quickly.
        clearTimeout(press.peek);
        press.peek = setTimeout(() => show(near), 90);
      }
      pillAt = near;
      pillPos = spot(near);
      pill.className = "nav-glide on held";
      pill.style.cssText = `transform:translate(${x}px,${y}px);width:${w}px;height:${h}px`;
      press.frame = requestAnimationFrame(slide);
    };
    const hold = () => { if (press && !press.on) { press.on = true; if (!still()) document.body.classList.add("sliding"); slide(); if (pillAt !== press.rest) show(pillAt); } };
    const letGo = (open) => {
      const p = press;
      press = null;
      if (!p) return;
      clearTimeout(p.timer);
      if (!p.on) return;
      cancelAnimationFrame(p.frame);
      clearTimeout(p.peek);
      const el = open ? pillAt : p.rest;
      // Letting go where the pill was resting changes nothing. A page opens at once; a topic opens in the menu.
      if (open && el !== p.rest && el.href && !el.target && !still()) { go(el, 0); return; }
      glideTo(el);
      showOwn();
      document.body.classList.remove("sliding");
      if (open && el !== p.rest) setTimeout(() => el.click(), still() ? 0 : 200);
    };
    drawer.addEventListener("touchstart", (e) => {
      const el = e.touches.length === 1 && e.target.closest(ITEMS);
      if (press) letGo(false);
      if (going || !el || el.matches(".signout")) return;
      const t = e.touches[0];
      press = { rest: pillAt, onPill: el === pillAt, x0: t.clientX, y0: t.clientY, y: t.clientY, on: false };
      if (!press.onPill) press.timer = setTimeout(hold, 220);
    }, { passive: true });
    drawer.addEventListener("touchmove", (e) => {
      if (!press) return;
      const t = e.touches[0];
      press.y = t.clientY;
      press.out = t.clientX > drawer.getBoundingClientRect().right + 24;
      if (!press.on) {
        if (Math.hypot(t.clientX - press.x0, t.clientY - press.y0) < 6) return;
        if (!press.onPill) { letGo(false); return; }
        hold();
      }
      e.preventDefault();
    }, { passive: false });
    // Sliding off the menu before letting go cancels.
    drawer.addEventListener("touchend", (e) => { if (press?.on) e.preventDefault(); letGo(!press?.out); });
    drawer.addEventListener("touchcancel", () => letGo(false));
    drawer.addEventListener("contextmenu", (e) => { if (press) e.preventDefault(); });
    // Opening a topic or changing the text size moves items, so the pill follows its item.
    const follow = new ResizeObserver(() => {
      if (!pillAt || press?.on || !document.body.classList.contains("menu-open")) return;
      const shut = pillAt.closest("details:not([open])") && !pillAt.matches("summary");
      if (shut || spot(pillAt) !== pillPos) glideTo(pillAt, false);
    });
    drawer.querySelectorAll("#siteNav, .account-panel").forEach((n) => follow.observe(n));
    // Coming back with the Back button returns the pill to this page's item.
    addEventListener("pageshow", (e) => { if (e.persisted) { going = false; showOwn(); document.body.classList.remove("sliding"); setMenu(false); glideTo(current(), false); } });
  }
  const setMenu = (open) => {
    document.body.classList.toggle("menu-open", open);
    drawer.inert = !open;
    drawer.setAttribute("aria-hidden", String(!open));
    btn.setAttribute("aria-expanded", String(open));
    if (open) { const cur = drawer.querySelector('[aria-current="page"]'); (cur || drawer.querySelector("a")).focus({ preventScroll: true }); cur?.scrollIntoView({ block: "nearest", behavior: "instant" }); glideTo(cur, false); }
    else btn.focus({ preventScroll: true });
  };
  btn?.addEventListener("click", () => setMenu(true));
  $("closeBtn")?.addEventListener("click", () => setMenu(false));
  scrim?.addEventListener("click", () => setMenu(false));
  document.addEventListener("keydown", (e) => { if (e.key === "Escape" && document.body.classList.contains("menu-open")) setMenu(false); });

  // Display preferences: text size and light/dark, remembered on this device.
  const root = document.documentElement;
  const store = (k, v) => { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch (e) {} };
  const sysDark = () => matchMedia("(prefers-color-scheme: dark)").matches;
  const syncPrefs = () => {
    const scale = root.style.getPropertyValue("--scale").trim() || "1", theme = root.dataset.theme || "dark";
    document.querySelectorAll("[data-scale]").forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.scale === scale)));
    document.querySelectorAll("[data-theme-set]").forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.themeSet === theme)));
  };
  const setTheme = (t) => { root.dataset.theme = t; store("theme", t); syncPrefs(); const m = document.querySelector('meta[name="theme-color"]'); if (m) m.content = t === "light" ? "#eef1ef" : "#0d1411"; };
  document.querySelectorAll("[data-scale]").forEach((b) => b.addEventListener("click", () => {
    root.style.setProperty("--scale", b.dataset.scale); store("scale", b.dataset.scale === "1" ? null : b.dataset.scale); syncPrefs();
  }));
  document.querySelectorAll("[data-theme-set]").forEach((b) => b.addEventListener("click", () => setTheme(b.dataset.themeSet)));
  $("themeBtn")?.addEventListener("click", () => {
    const dark = root.dataset.theme ? root.dataset.theme === "dark" : sysDark();
    setTheme(dark ? "light" : "dark");
  });
  syncPrefs();
  // "Aa" button opens the display panel; tap outside or press Esc to close.
  const aaBtn = $("aaBtn"), panel = $("prefsPanel");
  const setPanel = (open) => {
    if (!panel) return;
    panel.hidden = !open; aaBtn.setAttribute("aria-expanded", String(open));
    if (open) { panel.style.setProperty("--appbar-h", document.querySelector(".appbar").getBoundingClientRect().bottom + "px"); panel.querySelector('[aria-pressed="true"]')?.focus(); }
  };
  aaBtn?.addEventListener("click", (e) => { e.stopPropagation(); setPanel(panel.hidden); });
  document.addEventListener("click", (e) => { if (panel && !panel.hidden && !panel.contains(e.target)) setPanel(false); });
  document.addEventListener("keydown", (e) => { if (e.key === "Escape" && panel && !panel.hidden) { setPanel(false); aaBtn.focus(); } });

  const params = new URLSearchParams(location.search);
  if (params.get("q") && /\/search(\.html)?$/.test(location.pathname)) for (const id of ["q", "q2"]) if ($(id)) $(id).value = params.get("q");

  // Site-wide search (search.html)
  if ($("searchResults")) {
    const q = (params.get("q") || "").trim();
    const out = $("searchResults");
    if (!q) out.innerHTML = "<p>Type a word or phrase above.</p>";
    else getJSON("search-index.json").then((idx) => {
      const terms = q.toLowerCase().split(/\s+/).filter(Boolean);
      const hits = idx.map((e) => {
        const t = e.title.toLowerCase(), x = e.text.toLowerCase();
        let score = 0;
        for (const w of terms) { if (!t.includes(w) && !x.includes(w)) return null; score += (t.includes(w) ? 5 : 0) + x.split(w).length - 1; }
        return { e, score };
      }).filter(Boolean).sort((a, b) => b.score - a.score);
      $("searchCount").textContent = `${hits.length} result${hits.length === 1 ? "" : "s"} for “${q}”`;
      out.innerHTML = hits.length ? `<ol class="results">${hits.map(({ e }) => {
        const x = e.text, i = x.toLowerCase().indexOf(terms[0]);
        const snip = (i > 60 ? "…" : "") + x.slice(Math.max(0, i - 60), i + 160) + "…";
        return `<li><a href="${esc(e.url)}">${esc(e.title)}</a><br><small>${esc(snip)}</small></li>`;
      }).join("")}</ol>` : "<p>No matches. Try a different word, or browse the <a href=\"documents\">Document library</a>.</p>";
    }).catch(() => fail(out, "The search index"));
  }

  // Notifications are offered on phones only. Computers, tablets and headsets don't see them.
  const isPhone = (/iPhone|iPod/.test(navigator.userAgent) || /Android.*Mobile/.test(navigator.userAgent)) && !/OculusBrowser|Quest|VR /.test(navigator.userAgent);
  // Dashboard: offer notifications with one tap, so nobody has to find them in Settings.
  if (isPhone && $("pushAsk") && "Notification" in window && "serviceWorker" in navigator && "PushManager" in window) {
    const box = $("pushAsk");
    const b64 = (buf) => btoa(String.fromCharCode.apply(null, new Uint8Array(buf))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
    const key = (s) => Uint8Array.from(atob((s + "===".slice((s.length + 3) % 4)).replace(/-/g, "+").replace(/_/g, "/")), (c) => c.charCodeAt(0));
    // Subscribe this device and tell the site. Used after a yes, and quietly when permission was already given.
    const subscribe = () => Promise.all([navigator.serviceWorker.register("/sw.js").then(() => navigator.serviceWorker.ready), getJSON("../account/notifications?key=1")])
      .then(([reg, k]) => reg.pushManager.getSubscription().then((sub) => sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key(k.key) }))
        .then((sub) => { const f = new FormData(); f.append("csrf", k.csrf); f.append("action", "subscribe"); f.append("endpoint", sub.endpoint); f.append("p256dh", b64(sub.getKey("p256dh"))); f.append("auth", b64(sub.getKey("auth")));
          return fetch("../account/notifications", { method: "POST", body: f, credentials: "same-origin" }); }));
    let no = false;
    try { no = localStorage.getItem("pushAskNo") === "1"; } catch (e) {}
    if (Notification.permission === "granted") subscribe().catch(() => {});
    else if (Notification.permission === "default" && !no) {
      box.innerHTML = `<div class="ob-item push-ask"><strong>Get notifications on this phone</strong><span>Urgent notices and meeting reminders pop up even when the site isn’t open. Choose which ones in Settings.</span><p class="btn-row"><button type="button" class="btn" data-a="on">Turn on</button><button type="button" class="btn btn-ghost" data-a="no">Not now</button></p></div>`;
      box.hidden = false;
      box.addEventListener("click", (e) => {
        const a = e.target.closest("[data-a]");
        if (!a) return;
        if (a.dataset.a === "no") { try { localStorage.setItem("pushAskNo", "1"); } catch (e) {} box.hidden = true; return; }
        Notification.requestPermission().then((p) => {
          if (p !== "granted") { box.hidden = true; return; }
          return subscribe().then(() => { box.querySelector(".push-ask").innerHTML = "<strong>Notifications are on</strong><span>Change which ones you get in Settings.</span>"; setTimeout(() => { box.hidden = true; }, 5000); });
        }).catch(() => { box.hidden = true; });
      });
    }
  } else if (isPhone && $("pushAsk") && /iPhone|iPod/.test(navigator.userAgent)) {
    // iPhone and iPad only allow notifications for sites added to the home screen.
    const box = $("pushAsk");
    let no = false;
    try { no = localStorage.getItem("pushAskNo") === "1"; } catch (e) {}
    if (!no) {
      box.innerHTML = `<div class="ob-item push-ask"><strong>Get notifications on this iPhone</strong><span>Tap the Share button, then Add to Home Screen. Open the site from your home screen and you’ll be asked here.</span><p class="btn-row"><button type="button" class="btn btn-ghost" data-a="no">Not now</button></p></div>`;
      box.hidden = false;
      box.addEventListener("click", (e) => { if (!e.target.closest("[data-a]")) return; try { localStorage.setItem("pushAskNo", "1"); } catch (e) {} box.hidden = true; });
    }
  }

  // Dashboard: one To do list. Ballots, surveys, messages, new documents and account steps. Each drops off once done.
  if ($("todo")) Promise.all([
    getJSON("../account/ballots?open=1").catch(() => ({})),
    getJSON("data/documents.json").catch(() => ({ documents: [] })),
  ]).then(([{ ballots = [], optedIn, ballotChosen = true, pushOn = true, agendaItems = [], recsPending, acctPending = 0, docsPending = 0, surveys = [], committees = [], notices = [], acked = [], csrf = "", documents: added = [] }, { documents: listed = [] }]) => {
    const documents = listed.concat(added);
    const NEW_DOC_CATS = ["Meeting minutes", "Meeting agendas", "Ballot results", "Budgets", "Financial reports", "EACA policies", "Rules and regulations"];
    let seen = [];
    try { seen = JSON.parse(localStorage.getItem("seenDocs") || "[]"); } catch (e) {}
    // New = posted and dated in the last year, so older records added to the library don't show. Each stays until acknowledged.
    const year = new Date(Date.now() - 365 * 864e5).toISOString().slice(0, 10);
    const newDocs = document.documentElement.dataset.access === "limited" ? [] : documents.filter((d) => d.file && d.added >= year && (d.date || "") >= year && NEW_DOC_CATS.includes(d.category) && !seen.includes(d.file) && !acked.includes("doc:" + d.file)
      // A document added through the site keeps its "seen" mark when it moves to the permanent files.
      && !(d.lib && [...seen, ...acked].some((x) => String(x).endsWith("add-document?get=" + d.lib))))
      .sort((x, y) => y.date.localeCompare(x.date));
    // Grouped, each with how many are left. Messages count every unread message.
    const groups = [
      ["Notices", notices.map((x) => [esc(x.url), esc(x.title), esc(x.when) + " · " + esc(x.body), null, 1, x.id])],
      ["Ballots", ballots.filter((x) => !x.voted).map((x) => [esc(x.url), esc(x.title), `Vote by ${esc(x.deadline)} Eastern` + (optedIn ? "" : " · Paper ballot unless you choose email or app")])],
      ["Surveys", surveys.map((x) => [x.url, esc(x.title), `Closes ${esc(x.deadline)}. Answers are counted without names.`])],
      ["Messages", committees.map((c) => [c.url, esc(c.name), `${c.n} new message${c.n === 1 ? "" : "s"}`, null, c.n])],
      ["New documents", newDocs.map((d) => [esc(d.file), esc(d.title), esc(d.category) + (d.date ? " · " + esc(new Date(d.date + (d.date.length === 7 ? "-01" : "") + "T12:00").toLocaleDateString("en-US", d.date.length === 7 ? { month: "short", year: "numeric" } : { month: "short", day: "numeric", year: "numeric" })) : ""), null, 1, "doc:" + d.file])],
      ["EACA Board review", agendaItems.map((x) => ["issues?show=agenda", esc(x.title), "Agenda item · " + esc(x.note)])],
      ["Approvals", [
        acctPending > 0 && ["../account/neighbors#requests", "Account requests", "Waiting for your approval", null, acctPending],
        docsPending > 0 && ["../account/add-document#waiting", "Documents to add", "Check and approve for the library", null, docsPending],
        recsPending > 0 && ["directory#recommendations", "Recommendations", "Waiting for your approval", null, recsPending],
      ].filter(Boolean)],
      ["Account setup", [
        !pushOn && isPhone && ["../account/notifications", "Turn on notifications", "Get urgent notices and meeting reminders on this phone"],
        !ballotChosen && ["../account/ballots#ebal", "Choose how you get ballots", "Paper, email or app notification"],
      ].filter(Boolean)],
    ].map(([label, items]) => [label, items, items.reduce((n, x) => n + (x[4] || 1), 0)]).filter(([, items]) => items.length);
    if (!groups.length) return;
    const el = $("todo");
    // A row of types with their numbers. Tapping one opens its items as cards.
    el.innerHTML = `<span class="glance-label">To do</span><div class="todo-types">` + groups.map(([label, , n], i) =>
      `<button type="button" class="todo-type" aria-expanded="false" aria-controls="todo-${i}"><b>${n}</b><span>${label}</span></button>`).join("") + `</div>`
      + groups.map(([, items], i) => `<div class="todo-cards" id="todo-${i}" hidden>` + items.map(([u, t, d, doc, , nid]) => nid
        // A notice or new document: the arrow opens it, the X dismisses it. Either one acknowledges it.
        ? `<div class="ob-item ob-ack" data-notice="${esc(nid)}">` + (/\/portal\/(index\.html)?$/.test(u)
            ? `<div class="ob-main"><strong>${t}</strong><span>${d}</span></div>`
            : `<a class="ob-main" href="${u}" data-ack><strong>${t}</strong><span>${d}</span></a><a class="ob-go" href="${u}" data-ack aria-label="Open">→</a>`)
          + `<button type="button" class="ob-x" data-ack aria-label="Dismiss">×</button></div>`
        : `<a class="ob-item" href="${u}"${doc ? ` data-doc="${esc(doc)}"` : ""}><strong>${t}</strong><span>${d}</span><span class="ob-go" aria-hidden="true">→</span></a>`).join("") + (items.length > 1 && items.every((x) => x[5]) ? `<p class="btn-row"><button type="button" class="btn btn-ghost" data-ackall>Dismiss all</button></p>` : "") + `</div>`).join("");
    el.querySelectorAll(".todo-type").forEach((btn) => btn.addEventListener("click", () => {
      const open = btn.getAttribute("aria-expanded") !== "true";
      el.querySelectorAll(".todo-type").forEach((x) => { x.setAttribute("aria-expanded", "false"); $(x.getAttribute("aria-controls")).hidden = true; });
      btn.setAttribute("aria-expanded", String(open));
      $(btn.getAttribute("aria-controls")).hidden = !open;
    }));
    el.addEventListener("click", (e) => {
      const all = e.target.closest("[data-ackall]");
      if (all) {
        // Acknowledge every item in this type at once, then remove the type.
        const list = all.closest(".todo-cards"), f = new FormData();
        f.append("csrf", csrf); f.append("action", "ack");
        list.querySelectorAll("[data-notice]").forEach((c) => f.append("id[]", c.dataset.notice));
        fetch("../account/notifications", { method: "POST", body: f, credentials: "same-origin" }).catch(() => {});
        el.querySelector(`[aria-controls="${list.id}"]`).remove(); list.remove();
        if (!el.querySelector(".todo-type")) el.hidden = true;
        return;
      }
      const ack = e.target.closest("[data-ack]");
      if (ack) {
        const card = ack.closest("[data-notice]"), f = new FormData();
        f.append("csrf", csrf); f.append("action", "ack"); f.append("id", card.dataset.notice);
        fetch("../account/notifications", { method: "POST", body: f, credentials: "same-origin", keepalive: true }).catch(() => {});
        if (ack.tagName !== "BUTTON") return;
        // Take the card away and lower the count. The Notices type goes once none are left.
        const list = card.parentElement, tile = el.querySelector(`[aria-controls="${list.id}"]`);
        card.remove();
        const left = list.querySelectorAll("[data-notice]").length;  // the count of what is left in this type
        if (left) { tile.querySelector("b").textContent = left; if (left === 1) list.querySelector("[data-ackall]")?.parentElement.remove(); }
        else { tile.remove(); list.remove(); if (!el.querySelector(".todo-type")) el.hidden = true; }
        return;
      }
    });
    el.hidden = false;
  });

  // Document library (documents.html), and "recent additions" on the home page
  // Closed ballots are added from the member account system as soon as they close.
  if ($("docList") || $("recentDocs") || $("latestMinutes")) Promise.all([getJSON("data/documents.json"), getJSON("../account/ballots?library=1").catch(() => ({ documents: [] })), getJSON("data/classification.json").catch(() => ({ bodies: {}, classes: {}, codes: {} }))]).then(([{ categories, documents, records }, ballots, scheme]) => {
    documents = documents.concat(ballots.documents || []);
    // Dashboard: newest minutes and agenda, so these links stay current as documents are added.
    [["latestMinutes", "Meeting minutes"], ["latestAgenda", "Meeting agendas"]].forEach(([id, cat]) => {
      const el = $(id), d = documents.filter((x) => x.category === cat && x.file && x.date).sort((a, b) => b.date.localeCompare(a.date))[0];
      if (el && d) { el.href = d.file; el.querySelector("span").textContent = d.title.replace(/^(EACA meeting minutes|EACA meeting packet|Annual meeting minutes|Annual meeting packet), /, (m, k) => k.startsWith("Annual") ? "Annual meeting, " : "EACA meeting, "); }
    });
    // Closed ballots are filed under M.054 by the day they closed.
    const filed = {};
    (ballots.documents || []).filter((d) => d.category === "Ballot results" && !d.call && d.date).forEach((d) => {
      const n = `EACA M.054 ${d.date.slice(2, 10).replace(/-/g, "")}`, k = (filed[n] = (filed[n] || 0) + 1);
      d.call = k > 1 ? `${n}-${String(k).padStart(2, "0")}` : n;
    });
    // Restricted owners request each document file. Approved ones open as usual.
    const root = document.documentElement, limited = root.dataset.access === "limited";
    let granted = [];
    try { granted = JSON.parse(root.dataset.docs || "[]"); } catch (e) {}
    const link = (d) => !d.file ? `${esc(d.title)} <em>(file not yet available)</em>`
      : limited && !/^https?:/.test(d.file) && !granted.includes(d.file.split("#")[0]) ? `<a href="../account/doc-request?f=${encodeURIComponent(d.file)}">${esc(d.title)}</a> <em>(by request)</em>`
      : `<a href="${esc(d.file)}">${esc(d.title)}</a>`;
    if ($("recentDocs")) {
      const recent = documents.filter((d) => d.added).sort((a, b) => b.added.localeCompare(a.added)).slice(0, 5);
      $("recentDocs").innerHTML = recent.length ? `<ul>${recent.map((d) => `<li>${link(d)} <small class="cite">— ${esc(d.category)}, added ${esc(fmt(d.added))}</small></li>`).join("")}</ul>` : `<p class="missing">No documents have been posted yet.</p>`;
    }
    if (!$("docList")) return;
    const sel = $("docCat"), box = $("docSearch");
    sel.innerHTML = `<option value="">All categories</option>` + categories.map((c) => `<option>${esc(c)}</option>`).join("");
    if (params.get("q")) box.value = params.get("q");
    if (params.get("cat")) sel.value = params.get("cat");
    // Classification: the two digits after the letter name a series, such as F.02 for budgets.
    const codeOf = (d) => (d.call || "").split(" ")[1] || "";
    const about = (d) => { const c = scheme.codes[codeOf(d)]; return c ? `${d.call} ${c.label} ${c.series} ${scheme.classes[codeOf(d)[0]]} ${scheme.bodies[d.call.split(" ")[0]] || ""} ${d.covers || ""} ${d.creator || ""}` : ""; };
    const series = [...new Set(Object.keys(scheme.codes).map((k) => k.slice(0, 4)))];
    const ser = $("docSeries");
    const used = series.filter((p) => documents.some((d) => codeOf(d).startsWith(p)));
    ser.innerHTML = `<option value="">All series</option>` + used.map((p) => `<option value="${p}">${p} ${esc(scheme.codes[`${p}0`].series)}</option>`).join("");
    if (params.get("series")) ser.value = params.get("series");
    // A record row says what the library holds for it, and every request made for it.
    const month = (m) => new Date(Date.UTC(Math.floor(m / 12), m % 12, 1)).toLocaleDateString("en-US", { month: "long", year: "numeric", timeZone: "UTC" });
    const day = (x) => new Date(`${x}T00:00:00Z`).toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric", timeZone: "UTC" });
    const recordRow = (r) => {
      const re = new RegExp(r.match, "i");
      const held = documents.filter((x) => x.file && re.test(x.title)).sort((a, b) => (a.date || "").localeCompare(b.date || ""));
      const state = !held.length ? "Not in library" : r.complete ? "Available" : "Partially available";
      const name = (x) => !x.date ? x.title : r.monthly ? month(+x.date.slice(0, 4) * 12 + +x.date.slice(5, 7) - 1) : x.date.slice(0, 4);
      const have = held.map(name).join(", ");
      let missing = "";
      if (held.length && !r.complete && r.monthly) {
        const m = held.filter((x) => x.date).map((x) => +x.date.slice(0, 4) * 12 + +x.date.slice(5, 7) - 1);
        const gaps = m.slice(1).map((n, i) => n - m[i] > 1 ? (n - m[i] === 2 ? month(m[i] + 1) : `${month(m[i] + 1)} to ${month(n - 1)}`) : "").filter(Boolean);
        missing = [...gaps, `months before ${month(m[0])}`].join(", ");
      }
      const asked = (r.requests || []).map((q) => `Requested by ${esc(q.by)} on ${day(q.date)} · ${q.received ? `Received ${day(q.received)}` : "Outstanding"}${q.call ? ` · ${esc(q.call)}` : ""}${q.note ? `<br>${esc(q.note)}` : ""}`).join("<br>");
      return `<tr><td>${esc(r.name)}<br><span class="cite">${state}</span></td><td>${have ? `In the library: ${have}<br>` : ""}${missing ? `Not in the library: ${missing}<br>` : ""}<span class="cite">${asked}</span></td></tr>`;
    };
    // Meetings are listed by type of meeting, then by date, with one row for each meeting.
    const MEETING_DOCS = { "Meeting minutes": "Minutes", "Meeting agendas": "Packet", "Homeowner meeting notes": "Notes" };
    const MEETING_TYPES = ["Annual meetings", "Association meetings", "Homeowner meetings"];
    const meetingType = (d) => d.category === "Homeowner meeting notes" ? MEETING_TYPES[2] : /^annual meeting/i.test(d.title) ? MEETING_TYPES[0] : MEETING_TYPES[1];
    const meetingList = (items) => MEETING_TYPES.map((type) => {
      const dates = {};
      items.filter((d) => meetingType(d) === type).forEach((d) => (dates[d.date] = dates[d.date] || []).push(d));
      const rows = Object.keys(dates).sort().reverse().map((date) => {
        const found = dates[date].sort((a, b) => Object.keys(MEETING_DOCS).indexOf(a.category) - Object.keys(MEETING_DOCS).indexOf(b.category));
        const topics = (found[0].summary || "").replace(/\s*\b\d+ pages?\./, "");
        return `<li><p><strong>${esc(fmt(date))}</strong> ${found.map((d) => link({ ...d, title: MEETING_DOCS[d.category] })).join(" · ")}</p><p class="cite">${esc(topics)}</p></li>`;
      }).join("");
      return rows ? `<h3>${type}</h3><ul class="meet-list">${rows}</ul>` : "";
    }).join("");
    // Categories show as icon tiles. A tile swaps the tiles for its list, with a button to go back.
    const icon = (p) => `<svg viewBox="0 0 24 24" aria-hidden="true">${p}</svg>`;
    const ICONS = {
      "Vermont law": icon('<path d="M12 3v18M7 21h10M5 7h14M5 7l-3 7a3 3 0 0 0 6 0zM19 7l-3 7a3 3 0 0 0 6 0z"/>'),
      "Governing documents": icon('<path d="M4 5a2 2 0 0 1 2-2h13v15H6a2 2 0 0 0-2 2zM4 20a2 2 0 0 0 2 2h13v-4M8 7h7"/>'),
      "Meetings": icon('<circle cx="9" cy="8" r="3"/><path d="M3 20a6 6 0 0 1 12 0M16 5.5a3 3 0 0 1 0 5.5M18 14.5a6 6 0 0 1 3 5.5"/>'),
      "Money": icon('<path d="M12 2v20M17 6H9.5a3 3 0 0 0 0 6h5a3 3 0 0 1 0 6H6"/>'),
      "Purchase and property": icon('<path d="M3 11l9-8 9 8M5 9.5V21h14V9.5M10 21v-6h4v6"/>'),
      "Letters and notices": icon('<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>'),
    };
    let windows = [];
    const show = (i) => {
      const w = windows[i];
      $("docList").innerHTML = `<section class="votes doc-group doc-view"><button type="button" class="doc-back" data-back><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H4M11 5l-7 7 7 7"/></svg><span>All categories</span></button><h2>${esc(w.group)}<small>${w.count}</small></h2>${w.body}</section>`;
    };
    // The open category is kept in the browser history, so the phone's back button returns to the tiles.
    const toTop = () => $("docList").scrollIntoView();
    $("docList").addEventListener("click", (e) => {
      const t = e.target.closest("[data-win]");
      if (t) { history.pushState({ group: +t.dataset.win }, ""); show(+t.dataset.win); toTop(); $("docList").querySelector("[data-back]").focus({ preventScroll: true }); }
      else if (e.target.closest("[data-back]")) { if (history.state && history.state.group != null) history.back(); else { draw(); toTop(); } }
    });
    addEventListener("popstate", () => {
      const open = $("docList").querySelector(".doc-view"), i = history.state && history.state.group;
      if (i == null && !open) return;
      draw();
      if (i != null && windows[i]) show(i);
      toTop();
    });
    const draw = () => {
      const q = box.value.trim().toLowerCase(), c = sel.value, sr = ser.value;
      // Six groups, ordered from higher authority to lower. Anything unlisted goes under Letters and notices.
      const GROUPS = [["Vermont law", ["Relevant Vermont statutes"]],
        ["Governing documents", ["Declaration", "Bylaws", "Rules and regulations", "EACA policies"]],
        ["Meetings", ["Meeting minutes", "Meeting agendas", "Homeowner meeting notes", "Ballot results"]],
        ["Money", ["Budgets", "Financial reports"]],
        ["Purchase and property", ["Public Offering Statement", "Contracts", "Insurance documents"]],
        ["Letters and notices", ["Letters and notices"]]];
      const known = GROUPS.flatMap((g) => g[1]);
      GROUPS[5] = [GROUPS[5][0], ["Letters and notices", ...categories.filter((x) => !known.includes(x))]];
      const slug = (x) => x.toLowerCase().replace(/[^a-z0-9]+/g, "-");
      windows = [];
      let target = -1;
      const html = GROUPS.map(([group, cats]) => {
        let count = 0, hit = false;
        const shown = cats.filter((cat) => !c || cat === c);
        const meetings = [], missing = [];
        let body = shown.map((cat) => {
          // Chronological within each category, newest first; undated items last.
          const items = documents.filter((d) => d.category === cat && (!sr || codeOf(d).startsWith(sr)) && (!q || `${d.title} ${d.summary || ""} ${d.date || ""} ${about(d)}`.toLowerCase().includes(q)))
            .sort((a, b) => (b.date || "").localeCompare(a.date || ""));
          const wanted = (records || []).filter((r) => r.category === cat && (!sr || (r.codes || "").split(" ").some((k) => k.startsWith(sr))) && (!q || `${r.name} ${r.codes || ""}`.toLowerCase().includes(q)));
          if ((q || sr) && !items.length && !wanted.length) return "";
          count += items.length;
          if (location.hash === `#${slug(cat)}`) hit = true;
          if (MEETING_DOCS[cat]) { meetings.push(...items); missing.push(...wanted); return `<span id="${slug(cat)}"></span>`; }
          const head = cats.length > 1 ? `<h3>${esc(cat)}</h3>` : "";
          return `<div id="${slug(cat)}" class="doc-sub">${head}${items.length || wanted.length ? `<div class="scroll"><table><thead><tr><th>Document</th><th>Notes</th></tr></thead><tbody>${items.map((d) => `<tr><td>${link(d)}<br><span class="cite">${esc(d.date ? fmt(d.date) : "Undated")}${d.call ? ` · ${esc(d.call)}` : ""}</span></td><td>${d.summary ? `<details class="doc-desc"><summary>Description</summary><p>${statutes(esc(d.summary))}</p></details>` : ""}</td></tr>`).join("")}${wanted.map(recordRow).join("")}</tbody></table></div>` : `<p class="missing">None yet.</p>`}</div>`;
        }).join("");
        if (meetings.length || missing.length) body = meetingList(meetings) + body + (missing.length ? `<h3>Not in library</h3><div class="scroll"><table><tbody>${missing.map(recordRow).join("")}</tbody></table></div>` : "");
        else if (shown.every((cat) => MEETING_DOCS[cat])) body = "";
        if (!body) return "";
        // A search or filter shows its results on the page. Otherwise the group is a tile.
        if (q || c || sr) return `<section><details class="votes doc-cat doc-group" open><summary><h2>${esc(group)}<small>${count}</small></h2></summary>${body}</details></section>`;
        if (hit) target = windows.length;
        windows.push({ group, count, body });
        return `<button type="button" class="doc-tile" data-win="${windows.length - 1}">${ICONS[group]}<strong>${esc(group)}</strong><span>${count}</span></button>`;
      }).join("");
      $("docList").innerHTML = !html ? "<p>No documents match that search.</p>" : q || c || sr ? html : `<div class="doc-tiles">${html}</div>`;
      return target;
    };
    const filter = () => { history.replaceState(null, ""); draw(); };
    box.addEventListener("input", filter); sel.addEventListener("change", filter); ser.addEventListener("change", filter);
    const target = draw();
    // A link to one category, or a return to this page, opens that category.
    const back = history.state && history.state.group;
    if (back != null && windows[back]) show(back); else if (target >= 0) show(target);
    if (location.hash) { const t = document.getElementById(location.hash.slice(1)); if (t) t.scrollIntoView(); }
  }).catch(() => { fail($("docList"), "The document list"); fail($("recentDocs"), "Recent documents"); });

  // Fee tracker and financial comparisons (finances.html)
  // Fee chart: years evenly spaced on the x axis, line height proportional to the monthly fee.
  const feeChart = (rows) => {
    const y0 = rows[0].year, y1 = rows[rows.length - 1].year, n = y1 - y0 + 1;
    const W = 360, H = 220, L = 36, R = 6, T = 22, B = 26, pw = W - L - R, ph = H - T - B;
    const max = Math.max(...rows.map((r) => r.monthly)), top = Math.ceil(max / 100) * 100, slot = pw / n, bw = Math.min(22, slot * 0.7);
    const yy = (v) => T + ph - (v / top) * ph;
    let g = "";
    for (let v = 0; v <= top; v += 100) g += `<line class="fc-grid" x1="${L}" x2="${W - R}" y1="${yy(v)}" y2="${yy(v)}"/><text class="fc-ax" x="${L - 4}" y="${yy(v) + 3}" text-anchor="end">$${v}</text>`;
    let x = "";
    for (let i = 0; i < n; i++) { const yr = y0 + i; if (rows.some((r) => r.year === yr) || i % 2 === 0 || yr === y1) x += `<text class="fc-ax" x="${L + slot * (i + 0.5)}" y="${H - 8}" text-anchor="middle">’${String(yr).slice(2)}</text>`; }
    const pts = rows.map((r) => [L + slot * (r.year - y0 + 0.5), yy(r.monthly), r]);
    const segs = pts.slice(1).map((p, k) => { const q = pts[k]; const sx = p[2].year - q[2].year > 1 ? L + slot * (p[2].year - y0 - 0.5) : q[0]; return `<polyline class="fc-line" points="${q[0]},${q[1]} ${sx},${q[1]} ${p[0]},${p[1]}"/>`; }).join("");
    const held = pts.slice(1).filter((p, k) => p[2].year - pts[k][2].year > 1).map((p) => { const q = rows[rows.indexOf(p[2]) - 1]; return `The fee stayed at $${q.monthly} until ${p[2].year}.`; }).join(" ");
    const bars = segs + pts.map(([cx, cy, r]) => `<circle class="fc-dot" cx="${cx}" cy="${cy}" r="4"/><text class="fc-val" x="${cx}" y="${cy - 9}" text-anchor="middle">$${r.monthly}</text>`).join("");
    return `<svg class="fee-chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="Monthly HOA fee by year, ${rows.map((r) => `${r.year} ${money(r.monthly)}`).join(", ")}. ${held}">${g}${x}${bars}</svg>${held ? `<p class="cite">${held}</p>` : ""}`;
  };
  if ($("feeTracker")) getJSON("data/finances.json").then(({ fees, budgets, note }) => {
    const out = $("feeTracker");
    const rows = fees.filter((f) => f.monthly != null).sort((a, b) => a.year - b.year);
    if (!rows.length) out.innerHTML = `<p class="missing">${esc(note || "No historical fee data has been entered yet.")}</p>`;
    else {
      const max = Math.max(...rows.map((r) => r.monthly));
      out.innerHTML = `<p class="cite">Monthly common charge${rows[0].unitType ? ` (${esc(rows[0].unitType)})` : ""}, by fiscal year.</p>${feeChart(rows)}${(() => {
        // Every year from the first recorded fee. A year with no change carries the fee forward at 0%.
        const by = Object.fromEntries(rows.map((r) => [r.year, r.monthly])), all = [];
        let fee = rows[0].monthly;
        for (let y = rows[0].year + 1; y <= rows[rows.length - 1].year; y++) { const prev = fee; if (by[y] != null) fee = by[y]; all.push({ y, fee, c: (fee - prev) / prev * 100 }); }
        const max = Math.max(...all.map((p) => p.fee));
        return `<p class="cite">Monthly fee by year. The percent on the right is the increase from the year before.</p><div class="bars pct" role="img" aria-label="Monthly fee and percent increase by year, ${all.map((p) => `${p.y} ${money(p.fee)} ${Math.round(p.c * 10) / 10}%`).join(", ")}">${all.map((p) => `<div class="b"><span>${p.y}</span><span class="fill" style="width:${(p.fee / max * 100).toFixed(1)}%;background-size:${(max / p.fee * 100).toFixed(1)}% 100%">$${p.fee}</span><span class="v"><strong>${p.c > 0 ? "+" : ""}${Math.round(p.c * 10) / 10}%</strong></span></div>`).join("")}</div>`;
      })()}`;
    }
    const b = $("budgetCompare");
    if (!b) return;
    const years = budgets.filter((y) => y.lines && y.lines.length).sort((a, b) => a.year - b.year);
    if (!years.length) { b.innerHTML = `<p class="missing">No adopted budgets have been entered yet, so year-to-year comparisons cannot be shown.</p>`; return; }
    const cats = [...new Set(years.flatMap((y) => y.lines.map((l) => l.category)))];
    const val = (y, c) => y.lines.find((l) => l.category === c)?.amount;
    b.innerHTML = `<div class="scroll"><table><thead><tr><th>Category</th>${years.map((y) => `<th class="num">${esc(y.year)}</th>`).join("")}</tr></thead><tbody>${cats.map((c) => `<tr><td>${esc(c)}</td>${years.map((y) => `<td class="num">${money(val(y, c))}</td>`).join("")}</tr>`).join("")}<tr><th>Total</th>${years.map((y) => `<th class="num">${money(y.lines.reduce((s, l) => s + (l.amount || 0), 0))}</th>`).join("")}</tr></tbody></table></div><p class="cite">Sources: ${years.map((y) => `${esc(y.year)}: ${esc(y.source || "not recorded")}`).join("; ")}</p>`;
  }).catch(() => { fail($("feeTracker"), "Fee data"); fail($("budgetCompare"), "Budget data"); });

  // Calendar (calendar.html) and upcoming meetings (index.html)
  // "Add to Google Calendar" link for events with start and end times (Vermont time).
  const gcal = (e) => {
    if (!e.start || !e.end) return "";
    const d = e.date.replace(/-/g, ""), t = (x) => x.replace(":", "") + "00";
    return "https://calendar.google.com/calendar/render?" + new URLSearchParams({
      action: "TEMPLATE", text: e.title, dates: `${d}T${t(e.start)}/${d}T${t(e.end)}`, ctz: "America/New_York",
      location: e.location || "", details: [e.notes, "Listed on ethanallencondos.org"].filter(Boolean).join("\n"),
    });
  };
  if ($("calMonths") || $("calendarList") || $("upcoming") || $("gNext") || $("nextAnnual") || $("nextMeeting")) getJSON("data/calendar.json").then(({ events, recurring, deadlines = [] }) => {
    const today = todayStr();
    const li = (e) => `<li><time datetime="${esc(e.date)}">${esc(fmt(e.date))}${e.time ? `<br><small>${esc(e.time)}</small>` : ""}</time><div><strong>${esc(e.title)}</strong> <small class="cite">${esc(e.type)}</small>${e.location ? `<br>${esc(e.location)}` : ""}${e.notes ? `<br><small>${esc(e.notes)}</small>` : ""}${gcal(e) ? `<a class="cal-icon ev-cal" href="${esc(gcal(e))}" target="_blank" rel="noopener" aria-label="Add to Google Calendar" title="Add to Google Calendar"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M12 13v5M9.5 15.5h5"/></svg></a>` : ""}</div></li>`;
    const future = events.filter((e) => e.date >= today).sort((a, b) => a.date.localeCompare(b.date));
    if ($("nextAnnual")) { const n = future.find((e) => e.type === "Annual meeting"); $("nextAnnual").innerHTML = n ? `<ul class="events" style="list-style:none;padding:0">${li(n)}</ul>` : `<p class="missing">The next annual meeting date has not been announced.</p>`; }
    if ($("nextMeeting")) $("nextMeeting").innerHTML = future.length ? `<p class="nm-label">Next meeting</p><ul class="events" style="list-style:none;padding:0;margin:0">${li(future[0])}</ul>` : `<p class="missing">The next meeting date has not been announced.</p>`;
    if ($("gNext")) { const n = future[0]; $("gNext").innerHTML = n ? `<span class="glance-big">${esc(new Date(n.date + "T12:00").toLocaleDateString("en-US", { weekday: "short", month: "short", day: "numeric" }))}</span><span class="glance-list"><span>${esc(n.title)}</span><small>${esc([n.time, n.location].filter(Boolean).join(" · "))}</small></span>${gcal(n) ? `<a class="glance-more" href="${esc(gcal(n))}" target="_blank" rel="noopener">Add to Google Calendar <span aria-hidden="true">→</span></a>` : ""}` : `<p class="missing">The next meeting date has not been announced.</p>`; }
    if ($("upcoming")) $("upcoming").innerHTML = future.length ? `<ul class="events" style="list-style:none;padding:0">${future.slice(0, 4).map(li).join("")}</ul>` : `<p class="missing">No upcoming meeting dates have been published or confirmed.</p>`;
    // A carousel of the next 12 months, starting with this one.
    if ($("calMonths")) {
      const [y0, m0] = today.split("-").map(Number), pad = (n) => String(n).padStart(2, "0");
      const month = (i) => {
        const first = new Date(y0, m0 - 1 + i, 1), y = first.getFullYear(), m = first.getMonth();
        const key = `${y}-${pad(m + 1)}`, days = new Date(y, m + 1, 0).getDate(), name = first.toLocaleDateString("en-US", { month: "long", year: "numeric" });
        const list = events.filter((e) => e.date.startsWith(key)).sort((a, b) => a.date.localeCompare(b.date));
        // Deadlines set by the Bylaws or shown in records. They are not meetings, so they look different.
        const due = deadlines.flatMap((d) => d.yearly ? (d.yearly.slice(0, 2) === pad(m + 1) ? [{ ...d, date: `${y}-${d.yearly}` }] : [])
          : d.atAnnualMeeting ? list.filter((e) => e.type === "Annual meeting").map((e) => ({ ...d, date: e.date }))
          : d.date.startsWith(key) ? [d] : []);
        const dueLi = (d) => `<li class="due"><time datetime="${d.date}">${esc(fmt(d.date))}</time><div><strong>${esc(d.title)}</strong><br><small class="cite">${esc(d.tag || "Governing deadline")} · <a href="${esc(d.url)}">${esc(d.source)}</a></small></div></li>`;
        const rows = [...list.map((e) => [e.date, li(e)]), ...due.map((d) => [d.date, dueLi(d)])].sort((a, b) => a[0].localeCompare(b[0])).map((r) => r[1]);
        let cells = "<span></span>".repeat(first.getDay());
        for (let d = 1; d <= days; d++) {
          const date = `${key}-${pad(d)}`, on = list.some((e) => e.date === date);
          cells += `<span class="${on ? "on" : ""}${due.some((e) => e.date === date) ? " due" : ""}${date === today ? " today" : ""}">${d}</span>`;
        }
        return `<section class="calm-month" aria-label="${name}"><h2>${name}</h2><div class="calm-grid" aria-hidden="true">${["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"].map((d) => `<b>${d}</b>`).join("")}${cells}</div>${rows.length ? `<ul class="events" style="list-style:none;padding:0">${rows.join("")}</ul>` : `<p class="calm-none">Nothing announced for this month.</p>`}</section>`;
      };
      $("calMonths").innerHTML = `<div class="calm-nav"><button type="button" data-step="-1" aria-label="Previous month">←</button><button type="button" data-step="1" aria-label="Next month">→</button></div><div class="calm-track">${Array.from({ length: 12 }, (_, i) => month(i)).join("")}</div>`;
      const track = $("calMonths").querySelector(".calm-track"), [prev, next] = $("calMonths").querySelectorAll("button");
      const at = () => Math.round(track.scrollLeft / track.clientWidth);
      // The strip is as tall as the month showing, so a short month leaves no gap. Between two months it blends their heights.
      const fit = () => {
        const x = Math.min(Math.max(track.scrollLeft / track.clientWidth, 0), 11) || 0, i = Math.floor(x);
        const h = (n) => track.children[Math.min(n, 11)].getBoundingClientRect().height;
        track.style.height = `${Math.ceil(h(i) + (h(i + 1) - h(i)) * (x - i))}px`;
      };
      const mark = () => { prev.disabled = at() <= 0; next.disabled = at() >= 11; fit(); };
      [prev, next].forEach((b) => b.addEventListener("click", () => track.scrollTo({ left: (at() + Number(b.dataset.step)) * track.clientWidth, behavior: "smooth" })));
      track.addEventListener("scroll", mark, { passive: true }); mark();
      // Refit when the text size or screen width changes, or fonts finish loading.
      const sized = new ResizeObserver(fit);
      [...track.children].forEach((n) => sized.observe(n));
    }
    if ($("calendarList")) {
    const typeSel = $("calType");
    const types = [...new Set(events.map((e) => e.type))];
    typeSel.innerHTML = `<option value="">All types</option>` + types.map((t) => `<option>${esc(t)}</option>`).join("");
    const draw = () => {
      const t = typeSel.value, up = events.filter((e) => e.date >= today && (!t || e.type === t)).sort((a, b) => a.date.localeCompare(b.date));
$("calendarList").innerHTML = `<h3>Upcoming</h3>${up.length ? `<ul class="events" style="list-style:none;padding:0">${up.map(li).join("")}</ul>` : `<p class="missing">No upcoming dates of this type have been published or confirmed.</p>`}`;
    };
    typeSel.addEventListener("change", draw); draw();
    }
    if ($("recurring")) $("recurring").innerHTML = recurring.length ? `<ul>${recurring.map((r) => `<li><strong>${esc(r.title)}</strong>: ${esc(r.schedule)}${r.source ? ` <small class="cite">Source: ${esc(r.source)}</small>` : ""}</li>`).join("")}</ul>` : `<p class="missing">No recurring schedules (trash, recycling, snow removal, regular EACA Board meetings) have been confirmed yet.</p>`;
  }).catch(() => { fail($("calendarList"), "The calendar"); fail($("upcoming"), "Upcoming meetings"); fail($("gNext"), "The next meeting"); });

  // Contacts and board (contact.html, governance.html)
  // Dashboard: a link like index.html#payments opens that expandable section.
  const openHash = () => { const d = location.hash && document.getElementById(location.hash.slice(1)); if (d && d.matches("details.glance-d")) { d.open = true; d.scrollIntoView({ block: "center" }); } };
  openHash(); window.addEventListener("hashchange", openHash);
  // Dashboard "at a glance" (index.html): current dues and EACA Board, from the same data files as their pages.
  if ($("gDues")) getJSON("data/finances.json").then(({ fees }) => {
    const r = fees.filter((x) => x.monthly != null).sort((a, b) => b.year - a.year)[0];
    $("gDues").innerHTML = r ? `$${esc(String(r.monthly))}<small> per home, ${esc(String(r.year))}</small>` : "Not recorded";
  }).catch(() => fail($("gDues")));
  if ($("gBoard") || $("aBoard")) getJSON("data/contacts.json").then(({ board, organizations }) => {
    const emails = ((organizations || []).find((o) => o.id === "board")?.members || []).map((m) => m.email).filter(Boolean);
    if ($("aBoard") && emails.length) $("aBoard").href = "mailto:" + emails.join(",");
    if (!$("gBoard")) return;
    // Each position in bold with the name below, linked to what that position does in the Bylaws.
    const duty = (o) => ({ President: "bylaws.html#president", Secretary: "bylaws.html#secretary", Treasurer: "bylaws.html#treasurer", })[o] || (/^Member at large/.test(o) ? "bylaws.html#members-at-large" : "bylaws.html#art3");
    $("gBoard").innerHTML = board.length ? board.map((m) => `<li><a href="${duty(m.office)}"><strong>${esc(m.office)}</strong><span>${esc(m.name)}</span></a></li>`).join("") : "<li>Not confirmed</li>";
  }).catch(() => fail($("gBoard")));
  if ($("contacts") || $("boardList")) getJSON("data/contacts.json").then(({ board, organizations }) => {
    if ($("boardList")) $("boardList").innerHTML = board.length ? `<div class="scroll"><table><thead><tr><th>Office</th><th>Name</th></tr></thead><tbody>${board.map((m) => `<tr><td>${esc(m.office)}${m.source ? `<br><span class="cite">${esc(m.source)}</span>` : ""}</td><td>${m.name ? esc(m.name) : "<em>Not confirmed</em>"}<br><span class="cite">${esc(m.term || "Term not recorded")}</span></td></tr>`).join("")}</tbody></table></div>` : `<p class="missing">Current EACA Board members and officers have not been confirmed.</p>`;
    if ($("contacts")) $("contacts").innerHTML = organizations.map((o) => `<div class="card mt-card${o.id === "board" ? " eaca-card" : ""}" id="${esc(o.id)}" style="--t:${{ board: "var(--eaca-t)", pma: "var(--pma-c)" }[o.id] || "#3b6fe0"}"><div class="mt-head"><svg viewBox="0 0 24 24" aria-hidden="true">${{ board: '<circle cx="8" cy="8" r="3"/><circle cx="16" cy="8" r="3"/><path d="M2 20c0-3 3-5 6-5s6 2 6 5M10 20c0-3 3-5 6-5s6 2 6 5"/>', pma: '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/>' }[o.id] || '<path d="M3 21h18M5 21V10M9 21V10M15 21V10M19 21V10M2 10l10-6 10 6z"/>'}</svg><h3>${esc(o.name)}</h3></div><p>${esc(o.role)}</p>${o.members ? `<ul class="board-contacts">${o.members.map((m) => `<li><span>${esc(m.name)}</span><a href="mailto:${esc(m.email)}">${esc(m.email)}</a></li>`).join("")}</ul><p><a class="btn" href="mailto:${o.members.map((m) => esc(m.email)).join(",")}">Email the whole EACA Board</a></p>` : ""}${o.note ? `<p class="contact-note">${esc(o.note).replace(/([\w.]+@[\w.]+\.\w+)/g, '<a href="mailto:$1">$1</a>')}</p>` : ""}${o.offices ? o.offices.map((f) => `<p><strong>${esc(f.label)}</strong><br><a href="tel:${esc(f.phone.replace(/[^0-9+]/g, ""))}">${esc(f.phone)}</a><br><a href="mailto:${esc(f.email)}">${esc(f.email)}</a></p>`).join("") : ""}${["phone", "email", "hours", "address", "website"].map((k) => o[k] ? `<p>${k === "phone" || k === "email" ? "" : `<strong>${k[0].toUpperCase() + k.slice(1)}:</strong> `}${k === "website" ? `<a href="${esc(o[k])}" target="_blank" rel="noopener">${esc(o[k].replace(/^https?:\/\/(www\.)?/, "").replace(/\/$/, ""))}</a>` : k === "email" ? `<a href="mailto:${esc(o[k])}">${esc(o[k])}</a>` : k === "phone" ? `<a href="tel:${esc(o[k].replace(/[^0-9+]/g, ""))}">${esc(o[k])}</a>` : esc(o[k])}</p>` : "").join("")}${!o.phone && !o.email && !o.address && !o.members && !o.offices ? `<p class="missing">Contact details have not been confirmed.</p>` : ""}${o.source ? `<p class="cite">Source: ${esc(o.source)}</p>` : ""}</div>`).join("");
  }).catch(() => { fail($("contacts"), "Contacts"); fail($("boardList"), "EACA Board list"); });
}

// Show/hide button for every password field.
document.querySelectorAll('input[type="password"]').forEach((input) => {
  const wrap = document.createElement("div");
  wrap.className = "pw-wrap";
  input.parentNode.insertBefore(wrap, input);
  wrap.appendChild(input);
  const btn = document.createElement("button");
  btn.type = "button";
  btn.className = "pw-toggle";
  const eye = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  const off = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.6 5.1A10.4 10.4 0 0 1 12 5c6.5 0 10 7 10 7a17.6 17.6 0 0 1-2.6 3.6M6.6 6.6C3.7 8.4 2 12 2 12s3.5 7 10 7a9.7 9.7 0 0 0 5.4-1.6M9.9 9.9a3 3 0 0 0 4.2 4.2M3 3l18 18"/></svg>';
  const set = (shown) => {
    input.type = shown ? "text" : "password";
    btn.innerHTML = shown ? eye : off;
    btn.setAttribute("aria-label", shown ? "Hide password" : "Show password");
    btn.setAttribute("aria-pressed", shown ? "true" : "false");
  };
  set(false);
  btn.addEventListener("click", () => { set(input.type === "password"); input.focus(); });
  // Hide it again before the form is sent, so the browser doesn't save it as plain text.
  input.form && input.form.addEventListener("submit", () => set(false));
  wrap.appendChild(btn);
});

// "Read more" for long quoted reviews.
document.querySelectorAll(".review blockquote").forEach((q) => {
  q.classList.add("clamped");
  if (q.scrollHeight <= q.clientHeight + 2) { q.classList.remove("clamped"); return; }
  const b = document.createElement("button");
  b.type = "button";
  b.className = "read-more";
  b.textContent = "Read more";
  b.setAttribute("aria-expanded", "false");
  b.addEventListener("click", () => {
    const open = q.classList.toggle("clamped") === false;
    b.textContent = open ? "Show less" : "Read more";
    b.setAttribute("aria-expanded", String(open));
  });
  q.after(b);
});

// Declaration and Bylaws (declaration-bylaws.html): an index of articles, like the Vermont Statutes Online.
// Opening an article (or a section link such as #byl-3.7) shows that article alone, with a breadcrumb and previous/next links.
// Searching the page shows the full text again.
{
  const index = document.getElementById("legalIndex");
  const arts = [...document.querySelectorAll(".legal-art")];
  if (index && arts.length) {
    const docs = [...document.querySelectorAll(".legal")];
    const name = (a) => a.closest(".legal").id === "bylaws" ? "Bylaws" : "Declaration";
    const label = (a) => a.querySelector("h2").textContent.replace(/^(Declaration|Bylaws) Article (\d+)\s*/, "Article $2: ");
    const crumb = document.createElement("nav"); crumb.className = "legal-crumb"; crumb.setAttribute("aria-label", "Breadcrumb");
    const pager = document.createElement("nav"); pager.className = "legal-pager"; pager.setAttribute("aria-label", "Articles");
    docs[0].before(crumb); docs[docs.length - 1].after(pager);
    const q = document.getElementById("pageQ");
    const show = () => {
      const searching = q && q.value.trim();
      const h = decodeURIComponent(location.hash.slice(1));
      const t = h && document.getElementById(h);
      const art = t && (t.closest(".legal-art") || null);
      document.body.classList.toggle("legal-reading", !!art && !searching);
      if (!art || searching) { docs.forEach((d) => { d.hidden = !searching; [...d.children].forEach((c) => c.hidden = false); }); index.hidden = false; return false; }
      index.hidden = true;
      docs.forEach((d) => {
        const kids = [...d.children], mine = d.contains(art), first = d.querySelector(".legal-art"), last = [...d.querySelectorAll(".legal-art")].pop();
        d.hidden = !mine;
        kids.forEach((c) => { c.hidden = c.matches(".legal-art") ? c !== art : c.matches(".legal-title") ? false : (c.compareDocumentPosition(first) & Node.DOCUMENT_POSITION_FOLLOWING ? art !== first : art !== last); });
      });
      const i = arts.indexOf(art), prev = arts[i - 1], next = arts[i + 1];
      crumb.innerHTML = `<a href="#">Declaration and Bylaws</a> <span aria-hidden="true">›</span> ${name(art)} <span aria-hidden="true">›</span> <span>${label(art).split(":")[0]}</span>`;
      pager.innerHTML = `${prev ? `<a class="prev" href="#${prev.id}"><span>← Previous</span>${name(prev)} ${label(prev)}</a>` : "<span></span>"}<a class="up" href="#">All articles</a>${next ? `<a class="next" href="#${next.id}"><span>Next →</span>${name(next)} ${label(next)}</a>` : "<span></span>"}`;
      return t;
    };
    const go = () => { const t = show(); if (t) requestAnimationFrame(() => t.scrollIntoView({ block: "start" })); else if (!location.hash) window.scrollTo(0, 0); };
    window.addEventListener("hashchange", go);
    if (q) q.addEventListener("input", show);
    go();
  }
}

// In-page search (header search on long pages): hides sections, subsections and list entries that don't match, and highlights matches.
{
  const q = document.getElementById("pageQ");
  if (q) {
    const main = document.getElementById("main");
    const unit = q.form.dataset.unit || "section";
    const secs = [...main.querySelectorAll("section[id]")].filter((s) => !s.parentElement.closest("section[id]"));
    const extra = [...main.querySelectorAll(".org-cta, .org-cta + .cite, .toc-label, ul.toc, .legal-toc, .key, .dir-tile, .photo-panel")];
    const count = document.getElementById("pageCount");
    const HIDE = "guide-hide";
    const unmark = () => main.querySelectorAll("mark.gq").forEach((m) => { const t = document.createTextNode(m.textContent); m.replaceWith(t); t.parentNode.normalize(); });
    const markIn = (el, terms) => {
      const re = new RegExp("(" + terms.map((t) => t.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join("|") + ")", "gi");
      const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, { acceptNode: (n) => n.parentNode.closest("script,style,svg,mark,.guide-hide") ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT });
      const nodes = []; while (w.nextNode()) nodes.push(w.currentNode);
      for (const n of nodes) {
        if (!re.test(n.data)) continue; re.lastIndex = 0;
        const f = document.createDocumentFragment(); let last = 0;
        n.data.replace(re, (m, _g, i) => { f.append(n.data.slice(last, i)); const k = document.createElement("mark"); k.className = "gq"; k.textContent = m; f.append(k); last = i + m.length; });
        f.append(n.data.slice(last)); n.replaceWith(f);
      }
    };
    // Blocks inside a section: each h3 (or legal section paragraph) with what follows it, up to the next one.
    const blocks = (root) => {
      const out = []; let cur = null;
      for (const el of root.children) {
        if (el.matches("h3, p.sec")) { cur = [el]; out.push(cur); }
        else if (el.matches("h2")) cur = null;
        else if (cur) cur.push(el);
      }
      return out;
    };
    let timer;
    q.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(run, 150); });
    function run() {
      unmark();
      const terms = q.value.toLowerCase().split(/\s+/).filter((t) => t.length > 1);
      main.querySelectorAll("." + HIDE).forEach((e) => e.classList.remove(HIDE));
      if (!terms.length) { count.textContent = ""; return; }
      const has = (el) => { const t = (Array.isArray(el) ? el.map((e) => e.textContent).join(" ") : el.textContent).toLowerCase(); return terms.every((x) => t.includes(x)); };
      let n = 0;
      for (const s of secs) {
        if (!has(s)) { s.classList.add(HIDE); continue; }
        n++;
        const roots = [s, ...s.querySelectorAll(":scope > div:not([class*=card]):not(.flow):not(.scroll):not(.hier):not(.assess-compare)")];
        for (const r of roots) { const bl = blocks(r); if (bl.some(has)) bl.forEach((b) => { if (!has(b)) b.forEach((e) => e.classList.add(HIDE)); }); }
        s.querySelectorAll(".directory > li, .dir-search > li, .review-list > li").forEach((li) => { if (!has(li)) li.classList.add(HIDE); });
        s.querySelectorAll("ul.directory, ul.dir-search").forEach((u) => { if (!u.querySelector("li:not(.guide-hide)")) u.classList.add(HIDE); });
        markIn(s, terms);
      }
      extra.forEach((e) => e.classList.add(HIDE));
      const v = q.value.trim();
      count.textContent = n ? `${n} ${unit}${n === 1 ? " matches" : "s match"} “${v}”` : `Nothing on this page matches “${v}”. Try the full portal search.`;
    }
  }
}

// Owner Forum (issues.html): post with a goal, vote thumbs up or down, comment, escalate to a special meeting. Data from account/issues.
{
  const list = document.getElementById("issueList");
  if (list) {
    const API = "../account/issues";
    const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
    const para = (s) => esc(s).split(/\n{2,}/).map((p) => `<p>${p.replace(/\n/g, "<br>")}</p>`).join("");
    const date = (d) => { const [y, m, dd] = String(d).split("-").map(Number); return new Date(y, m - 1, dd).toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" }); };
    const up = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10v11M15 5.9 14 10h5.8a2 2 0 0 1 1.9 2.6l-2.3 7A2 2 0 0 1 17.5 21H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1h2.8a2 2 0 0 0 1.8-1.1L12 2a3.1 3.1 0 0 1 3 3.9z"/></svg>';
    const down = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 14V3M9 18.1 10 14H4.2a2 2 0 0 1-1.9-2.6l2.3-7A2 2 0 0 1 6.5 3H20a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-2.8a2 2 0 0 0-1.8 1.1L12 22a3.1 3.1 0 0 1-3-3.9z"/></svg>';
    const GOALS = { discuss: "Discussion", advice: "Advice wanted", agenda: "Agenda item", special: "Special meeting" };
    const specialNote = '<p class="goal-note">Support here isn’t a request. Owners of at least 4 of the 19 homes can require the Secretary to call a special meeting. A thumbs up says you’re willing. Once 4 homes are, they see each other’s first names and unit numbers. <a href="participation#concerns">How to call a special meeting</a></p>';
    let state = { issues: [], csrf: "" }, onlyAgenda = new URLSearchParams(location.search).get("show") === "agenda", showIgnored = false, sort = "top", open = new Set(), more = new Set(), managing = new Set();
    const msg = document.getElementById("issueMsg");
    const say = (t, bad) => { msg.textContent = t; msg.className = "issue-msg" + (bad ? " bad" : ""); };
    const call = (data) => {
      const body = new URLSearchParams({ ...data, csrf: state.csrf });
      return fetch(API, { method: data ? "POST" : "GET", body: data ? body : undefined, credentials: "same-origin", headers: data ? { "Content-Type": "application/x-www-form-urlencoded" } : {} })
        .then((r) => r.json().then((j) => { if (!r.ok) throw new Error(j.error || "Something went wrong."); return j; }));
    };
    const render = () => {
      const hidden = state.issues.filter((x) => x.ignored).length;
      const toggle = hidden ? `<p class="ignored-toggle"><button type="button" class="link-btn" data-showign>${showIgnored ? "Hide ignored issues" : `Show ${hidden} ignored issue${hidden === 1 ? "" : "s"}`}</button></p>` : "";
      const banner = onlyAgenda ? `<p class="agenda-banner">Showing agenda requests${state.board ? ", not yet reviewed first" : ""}. <button type="button" class="link-btn" data-all>Show all issues</button></p>` : "";
      const items = state.issues.filter((x) => (showIgnored || !x.ignored) && (!onlyAgenda || x.goal === "agenda") && !!x.resolved === (sort === "closed")).sort((a, b) => (onlyAgenda ? !!a.reviewed - !!b.reviewed : 0) || (sort === "closed" ? b.resolved.localeCompare(a.resolved) : sort === "new" ? b.created.localeCompare(a.created) : (b.up - b.down) - (a.up - a.down) || b.up - a.up));
      if (!items.length) { list.innerHTML = banner + (onlyAgenda ? '<p class="issue-empty">No agenda requests right now.</p>' : state.issues.length ? '<p class="issue-empty">No issues to show.</p>' : '<p class="issue-empty">No issues yet. Be the first to raise one.</p>') + toggle; return; }
      list.innerHTML = banner + items.map((x) => `<article class="issue${x.ignored ? " is-ignored" : ""}" data-id="${esc(x.id)}">
        <div class="issue-main"><span class="goal-tag goal-${esc(x.goal)}">${esc(GOALS[x.goal] || GOALS.discuss)}</span><h3>${esc(x.title)}</h3><p class="issue-meta"><strong>${esc(state.statuses[x.status])}</strong> · Opened ${date(x.created)}${x.mine ? " by you" : x.name ? ` by ${esc(x.name)}` : ""} · Last activity ${date(x.active)}${x.goal === "discuss" ? "" : ` · Household support: ${x.homes} of 19 homes`}</p>${x.summary ? `<div class="issue-body-note"><p><strong>${x.status === "closed" ? "Closed without resolution" : "How it was resolved"}:</strong></p>${para(x.summary)}</div>` : ""}<div class="issue-body">${para(x.body)}</div><button type="button" class="link-btn read-more" data-more hidden>${more.has(x.id) ? "Show less" : "Read more"}</button>
        ${x.goal === "special" ? specialNote + (x.backers.length ? `<p class="goal-note"><strong>Willing to call it:</strong> ${x.backers.map(esc).join(", ")}</p>` : "") : ""}
        ${x.files.length ? `<p class="issue-meta">Attachments: ${x.files.map((f) => `<a href="${API}?file=${esc(f.id)}" target="_blank" rel="noopener">${esc(f.name)}</a>${x.canManage ? ` <button type="button" class="link-btn" data-unfile="${esc(f.id)}">Remove</button>` : ""}`).join(" · ")}</p>` : ""}
        <p class="issue-meta issue-acts">${x.escalated ? `Escalated ${date(x.escalated)}` : ""}${x.reviewed ? ` · reviewed by the EACA Board ${date(x.reviewed)}` : ""}${state.board && x.goal === "agenda" ? ` · <button type="button" class="link-btn" data-rev>${x.reviewed ? "Undo reviewed" : "Mark reviewed"}</button>` : ""}${x.mine && x.goal !== "special" && !x.resolved ? ` · <button type="button" class="link-btn" data-esc>Escalate to a special meeting</button>` : ""}${x.mine ? "" : ` · <button type="button" class="link-btn" data-ign>${x.ignored ? "Stop ignoring" : "Ignore"}</button>`}${x.canDelete ? ` · <button type="button" class="link-btn" data-del>Delete</button>` : ""}</p></div>
${x.goal === "discuss" ? "" : `        <div class="issue-votes">
          <button type="button" class="thumb up${x.vote === 1 ? " on" : ""}" data-v="1" aria-pressed="${x.vote === 1}" aria-label="Thumbs up, ${x.up}">${up}<span>${x.up}</span></button>
          <button type="button" class="thumb down${x.vote === -1 ? " on" : ""}" data-v="-1" aria-pressed="${x.vote === -1}" aria-label="Thumbs down, ${x.down}">${down}<span>${x.down}</span></button>
        </div>`}
        ${x.updates.length ? `<div class="issue-comments"><p class="issue-meta"><strong>Progress</strong></p><ul>${x.updates.map((u) => `<li><div>${para(u.text)}</div><p class="issue-meta">${esc(u.name)} · ${date(u.created)}</p></li>`).join("")}</ul></div>` : ""}
        ${x.canManage ? `<details class="issue-comments" data-manage${managing.has(x.id) ? " open" : ""}><summary>Update this issue</summary>
          <form class="issue-form detail-form" data-act="status"><label>Status<select name="status">${Object.entries(state.statuses).map(([k, l]) => `<option value="${k}"${k === x.status ? " selected" : ""}>${esc(l)}</option>`).join("")}</select></label><label>Resolution summary, needed to close<textarea name="text" rows="3" maxlength="1000">${esc(x.summary)}</textarea></label><p class="issue-meta">A status doesn’t send anything to the EACA Board.</p><button type="submit" class="btn">Save status</button></form>
          <form class="issue-form detail-form" data-act="progress"><label>Progress update<textarea name="text" rows="3" maxlength="1000" required></textarea></label><button type="submit" class="btn">Add update</button></form>
          <form class="issue-form detail-form" data-act="attach"><label>Photo or PDF, up to 6 MB<input type="file" name="file" accept="image/jpeg,image/png,image/webp,application/pdf" required></label><p class="issue-meta">All members can open it. Leave out other people’s private information.</p><button type="submit" class="btn">Attach</button></form>
        </details>` : ""}
        <details class="issue-comments"${open.has(x.id) ? " open" : ""}><summary>${x.comments.length} comment${x.comments.length === 1 ? "" : "s"}</summary>
          <ul>${x.comments.map((c) => `<li><div>${para(c.text)}</div><p class="issue-meta">${c.mine ? "You" : c.name ? esc(c.name) : "Anonymous"} · ${date(c.created)}${c.mine ? ` · <button type="button" class="link-btn" data-delc="${esc(c.id)}">Delete</button>` : (state.admin ? ` · <button type="button" class="link-btn" data-delc="${esc(c.id)}">Remove</button>` : "")}</p></li>`).join("")}</ul>
          <form class="comment-form"><label class="sr" for="c-${esc(x.id)}">Add a comment</label><textarea id="c-${esc(x.id)}" rows="2" maxlength="1000" required placeholder="Add a comment"></textarea><button type="submit" class="btn">Comment</button></form>
        </details></article>`).join("") + toggle;
      list.querySelectorAll(".issue-acts").forEach((p) => { const t = p.firstChild; if (t && t.nodeType === 3) t.textContent = t.textContent.replace(/^\s*·\s*/, ""); });
      list.querySelectorAll(".issue").forEach((a) => { const b = a.querySelector(".issue-body"); if (b.scrollHeight > parseFloat(getComputedStyle(b).lineHeight) * 4.5) { a.querySelector("[data-more]").hidden = false; if (!more.has(a.dataset.id)) b.classList.add("clamp"); } });
    };
    const load = (p) => p.then((j) => { state = j; render(); }).catch((e) => { list.innerHTML = `<p class="missing">${esc(e.message)}</p>`; });
    load(call());
    document.querySelectorAll(".issue-sort button").forEach((b) => b.addEventListener("click", () => {
      sort = b.dataset.sort; document.querySelectorAll(".issue-sort button").forEach((o) => o.setAttribute("aria-pressed", String(o === b))); render();
    }));
    // A bit of guidance for each choice in "What are you looking for?"
    const HINTS = {
      discuss: "A conversation among owners. Posts here aren’t sent to the EACA Board.",
      advice: "Ask other owners for ideas or experience.",
      agenda: "EACA Board members will be notified on their dashboard of your request to add this issue to the agenda. No response is guaranteed. Owners may raise issues at owners’ meetings even if they aren’t on the agenda.",
      special: "Support here isn’t a request. Owners of at least 4 of the 19 homes can require the Secretary to call a special meeting. Once 4 homes give a thumbs up, they see each other’s first names and unit numbers.",
    };
    const goalSel = document.getElementById("issueGoal"), goalHint = document.getElementById("goalHint");
    const showHint = () => { goalHint.textContent = HINTS[goalSel.value] || ""; goalHint.className = "goal-hint goal-hint-" + goalSel.value; };
    goalSel.addEventListener("change", showHint); showHint();
    document.getElementById("issueForm").addEventListener("submit", (e) => {
      e.preventDefault(); const f = e.target;
      say("Posting…");
      call({ action: "create", title: f.title.value, body: f.body.value, goal: f.goal.value }).then((j) => { state = j; sort = "new"; document.querySelectorAll(".issue-sort button").forEach((o) => o.setAttribute("aria-pressed", String(o.dataset.sort === "new"))); render(); f.reset(); showHint(); say("Posted."); })
        .catch((err) => say(err.message, true));
    });
    list.addEventListener("click", (e) => {
      if (e.target.closest("[data-showign]")) { showIgnored = !showIgnored; render(); return; }
      if (e.target.closest("[data-all]")) { onlyAgenda = false; history.replaceState(null, "", location.pathname); render(); return; }
      const art = e.target.closest(".issue"); if (!art) return; const id = art.dataset.id; const x = state.issues.find((i) => i.id === id);
      if (e.target.closest("[data-more]")) { more.has(id) ? more.delete(id) : more.add(id); render(); return; }
      const t = e.target.closest(".thumb");
      if (t) {
        const v = Number(t.dataset.v);
        // On a special meeting request, a thumbs up offers your name to the other supporters.
        const join = x.goal === "special" && v === 1 && !x.backing;
        if (join && !confirm("Are you willing to help call a special meeting? Once 4 homes are, each sees the others’ first names and unit numbers.")) return;
        load(call({ action: "vote", id, v: !join && x.vote === v ? 0 : v, ...(v === 1 ? { share: 1 } : {}) })); return;
      }
      const uf = e.target.closest("[data-unfile]");
      if (uf) { if (confirm("Remove this attachment?")) load(call({ action: "unattach", id, fid: uf.dataset.unfile })); return; }
      if (e.target.closest("[data-rev]")) { load(call({ action: "review", id, v: x.reviewed ? 0 : 1 })); return; }
      if (e.target.closest("[data-ign]")) { load(call({ action: "ignore", id, v: x.ignored ? 0 : 1 })); return; }
      if (e.target.closest("[data-esc]") && confirm("Escalate this issue to a request for a special meeting? It will be marked Special meeting for everyone.")) { load(call({ action: "escalate", id })); return; }
      if (e.target.closest("[data-del]") && confirm("Delete this issue and its comments?")) { load(call({ action: "delete", id })); return; }
      const dc = e.target.closest("[data-delc]");
      if (dc && confirm("Delete this comment?")) { open.add(id); load(call({ action: "delete", id, cid: dc.dataset.delc })); }
    });
    list.addEventListener("toggle", (e) => { const art = e.target.closest(".issue"); const set = e.target.matches("[data-manage]") ? managing : open; if (art) e.target.open ? set.add(art.dataset.id) : set.delete(art.dataset.id); }, true);
    list.addEventListener("submit", (e) => {
      e.preventDefault(); const art = e.target.closest(".issue"); const ta = e.target.querySelector("textarea");
      const act = e.target.dataset.act;
      if (act) {
        // Status, progress and attachments. Sent as form data so files can go with them.
        const body = new FormData(e.target);
        body.append("action", act); body.append("id", art.dataset.id); body.append("csrf", state.csrf);
        managing.add(art.dataset.id);
        fetch(API, { method: "POST", body, credentials: "same-origin" }).then((r) => r.json().then((j) => { if (!r.ok) throw new Error(j.error || "Something went wrong."); state = j; render(); })).catch((err) => alert(err.message));
        return;
      }
      open.add(art.dataset.id);
      call({ action: "comment", id: art.dataset.id, text: ta.value }).then((j) => { state = j; render(); }).catch((err) => alert(err.message));
    });
  }
}

// Homeowner recommendations (directory.html): share a provider, vote thumbs up or down, comment. Data from account/recs.
{
  const list = document.getElementById("recList");
  if (list) {
    const API = "../account/recs";
    const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
    const para = (s) => esc(s).split(/\n{2,}/).map((p) => `<p>${p.replace(/\n/g, "<br>")}</p>`).join("");
    const date = (d) => { const [y, m, dd] = String(d).split("-").map(Number); return new Date(y, m - 1, dd).toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" }); };
    const up = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10v11M15 5.9 14 10h5.8a2 2 0 0 1 1.9 2.6l-2.3 7A2 2 0 0 1 17.5 21H4a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1h2.8a2 2 0 0 0 1.8-1.1L12 2a3.1 3.1 0 0 1 3 3.9z"/></svg>';
    const down = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 14V3M9 18.1 10 14H4.2a2 2 0 0 1-1.9-2.6l2.3-7A2 2 0 0 1 6.5 3H20a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-2.8a2 2 0 0 0-1.8 1.1L12 22a3.1 3.1 0 0 1-3-3.9z"/></svg>';
    let state = { recs: [], csrf: "" }, open = new Set();
    const msg = document.getElementById("recMsg");
    const say = (t, bad) => { msg.textContent = t; msg.className = "issue-msg" + (bad ? " bad" : ""); };
    const call = (data) => fetch(API, data ? { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: new URLSearchParams({ ...data, csrf: state.csrf }) } : { credentials: "same-origin" })
      .then((r) => r.json().then((j) => { if (!r.ok) throw new Error(j.error || "Something went wrong."); return j; }));
    const render = () => {
      if (!state.recs.length) { list.innerHTML = '<p class="issue-empty">No recommendations yet.</p>'; return; }
      const items = [...state.recs].sort((a, b) => (b.up - b.down) - (a.up - a.down) || b.created.localeCompare(a.created));
      list.innerHTML = items.map((x) => `<article class="issue" data-id="${esc(x.id)}">
        <div class="issue-main">${x.pending ? `<span class="goal-tag goal-advice">Waiting for approval</span>` : ""}<h3>${esc(x.provider)}</h3>${x.service || x.phone || x.web ? `<p class="issue-meta">${[x.service && esc(x.service), x.phone && `<a href="tel:${esc(x.phone.replace(/[^0-9+]/g, ""))}">${esc(x.phone)}</a>`, /^https?:/i.test(x.web) && `<a href="${esc(x.web)}" target="_blank" rel="noopener nofollow">Website</a>`].filter(Boolean).join(" · ")}</p>` : ""}<div class="issue-body">${para(x.body)}</div>
        <p class="issue-meta">${x.mine ? "You" : esc(x.name)} · ${date(x.created)}${state.admin && x.pending ? ` · <button type="button" class="link-btn" data-ok>Approve</button>` : ""}${x.canDelete ? ` · <button type="button" class="link-btn" data-del>Delete</button>` : ""}</p>${state.admin ? `<details class="rec-details"><summary>Company details</summary><form class="issue-form detail-form">${[["provider", "Provider", x.provider], ["service", "Kind of service", x.service], ["phone", "Phone", x.phone], ["web", "Website", x.web]].map(([n, l, v]) => `<label>${l}<input name="${n}" value="${esc(v)}" maxlength="200"></label>`).join("")}<button type="submit" class="btn">Save</button></form></details>` : ""}</div>
${x.pending ? "" : `        <div class="issue-votes">
          <button type="button" class="thumb up${x.vote === 1 ? " on" : ""}" data-v="1" aria-pressed="${x.vote === 1}" aria-label="Thumbs up, ${x.up}">${up}<span>${x.up}</span></button>
          <button type="button" class="thumb down${x.vote === -1 ? " on" : ""}" data-v="-1" aria-pressed="${x.vote === -1}" aria-label="Thumbs down, ${x.down}">${down}<span>${x.down}</span></button>
        </div>
        <details class="issue-comments"${open.has(x.id) ? " open" : ""}><summary>${x.comments.length} comment${x.comments.length === 1 ? "" : "s"}</summary>
          <ul>${x.comments.map((c) => `<li><div>${para(c.text)}</div><p class="issue-meta">${c.mine ? "You" : esc(c.name)} · ${date(c.created)}${c.mine || state.admin ? ` · <button type="button" class="link-btn" data-delc="${esc(c.id)}">${c.mine ? "Delete" : "Remove"}</button>` : ""}</p></li>`).join("")}</ul>
          <form class="comment-form"><label class="sr" for="rc-${esc(x.id)}">Add a comment</label><textarea id="rc-${esc(x.id)}" rows="2" maxlength="1000" required placeholder="Add a comment"></textarea><button type="submit" class="btn">Comment</button></form>
        </details>`}</article>`).join("");
    };
    const load = (p) => p.then((j) => { state = j; render(); }).catch((e) => { list.innerHTML = `<p class="issue-empty">${esc(e.message)}</p>`; });
    load(call());
    document.getElementById("recForm").addEventListener("submit", (e) => {
      e.preventDefault(); const f = e.target;
      say("Adding…");
      call({ action: "create", provider: f.provider.value, v: f.v.value, body: f.body.value })
        .then((j) => { state = j; render(); f.reset(); say(state.admin ? "Added." : "Sent to the administrator for approval."); }).catch((err) => say(err.message, true));
    });
    list.addEventListener("click", (e) => {
      const art = e.target.closest(".issue"); if (!art) return; const id = art.dataset.id, x = state.recs.find((i) => i.id === id);
      const t = e.target.closest(".thumb");
      if (t) { const v = Number(t.dataset.v); load(call({ action: "vote", id, v: x.vote === v ? 0 : v })); return; }
      if (e.target.closest("[data-ok]")) { load(call({ action: "approve", id })); return; }
      if (e.target.closest("[data-del]") && confirm("Delete this recommendation and its comments?")) { load(call({ action: "delete", id })); return; }
      const dc = e.target.closest("[data-delc]");
      if (dc && confirm("Delete this comment?")) { open.add(id); load(call({ action: "delete", id, cid: dc.dataset.delc })); }
    });
    list.addEventListener("toggle", (e) => { const art = e.target.closest(".issue"); if (art) e.target.open ? open.add(art.dataset.id) : open.delete(art.dataset.id); }, true);
    list.addEventListener("submit", (e) => {
      e.preventDefault(); const art = e.target.closest(".issue");
      if (e.target.classList.contains("detail-form")) { const f = e.target.elements; load(call({ action: "details", id: art.dataset.id, provider: f.provider.value, service: f.service.value, phone: f.phone.value, web: f.web.value })); return; }
      open.add(art.dataset.id);
      call({ action: "comment", id: art.dataset.id, text: e.target.querySelector("textarea").value }).then((j) => { state = j; render(); }).catch((err) => alert(err.message));
    });
  }
}

/* Installable app: service worker, "Download the app" bar, and clearing saved pages on sign-out. */
(function () {
  if ("serviceWorker" in navigator) {
    window.addEventListener("load", function () {
      navigator.serviceWorker.register("/sw.js").then(function (reg) { reg.update(); }).catch(function () {});
    });
    var hadController = !!navigator.serviceWorker.controller, reloaded = false;
    navigator.serviceWorker.addEventListener("controllerchange", function () {
      if (hadController && !reloaded) { reloaded = true; location.reload(); }
    });
  }

  document.addEventListener("submit", function (e) {
    var f = e.target;
    const act = f.getAttribute("action") || ""; if (act.indexOf("logout") < 0) return;
    try {
      if (navigator.serviceWorker && navigator.serviceWorker.controller) navigator.serviceWorker.controller.postMessage("clear");
      // Signing out also stops notifications on this device.
      if (navigator.serviceWorker) navigator.serviceWorker.getRegistration().then(function (r) { return r && r.pushManager && r.pushManager.getSubscription(); }).then(function (s) { if (s) s.unsubscribe(); });
      if (window.caches) caches.keys().then(function (ks) { ks.forEach(function (k) { caches.delete(k); }); });
    } catch (err) {}
  }, true);

  var standalone = window.matchMedia("(display-mode: standalone), (display-mode: minimal-ui)").matches || navigator.standalone === true;
  var mobile = window.matchMedia("(max-width: 800px)").matches && window.matchMedia("(pointer: coarse)").matches;
  var KEY = "appBarHiddenUntil", deferred = null;
  var ua = navigator.userAgent;
  var ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);

  // Chrome and Edge fire beforeinstallprompt only when the app is not installed,
  // so there the bar waits for it. That way it comes back after an uninstall.
  var waitForPrompt = "onbeforeinstallprompt" in window;
  window.addEventListener("beforeinstallprompt", function (e) { e.preventDefault(); deferred = e; if (waitForPrompt) show(true); });
  window.addEventListener("appinstalled", function () { deferred = null; removeBar(); });

  function hiddenNow() { try { var t = +(localStorage.getItem(KEY) || 0); return Date.now() < t && t < Date.now() + 15 * 864e5; } catch (e) { return false; } }
  function hide(days) {
    try { localStorage.setItem(KEY, String(Date.now() + days * 864e5)); } catch (e) {}
    removeBar();
  }
  function removeBar() {
    var bar = document.getElementById("appBar"); if (bar) bar.remove();
    document.body.classList.remove("has-app-bar");
    var sheet = document.getElementById("appSheet"); if (sheet) sheet.remove();
  }
  function steps() {
    var old = document.getElementById("appSheet"); if (old) { old.remove(); return; }
    var s = document.createElement("div");
    s.id = "appSheet"; s.className = "app-sheet"; s.setAttribute("role", "dialog"); s.setAttribute("aria-label", "Add the app to your home screen");
    s.innerHTML = ios
      ? '<p><strong>Add the app to your home screen</strong></p><ol><li>Tap the Share button <span aria-hidden="true">&#x2B06;&#xFE0E;</span> in the browser bar.</li><li>Tap <strong>Add to Home Screen</strong>.</li><li>Tap <strong>Add</strong>.</li></ol>'
      : '<p><strong>Add the app to your home screen</strong></p><ol><li>Tap the browser menu <span aria-hidden="true">&#x22EE;</span>.</li><li>Tap <strong>Install app</strong> or <strong>Add to Home screen</strong>.</li><li>Tap <strong>Install</strong>.</li></ol>';
    document.body.appendChild(s);
  }
  function show(prompted) {
    if (waitForPrompt && prompted !== true) return;
    if (standalone || !mobile || hiddenNow() || document.getElementById("appBar")) return;
    var bar = document.createElement("div");
    bar.id = "appBar"; bar.className = "app-bar"; bar.setAttribute("role", "region"); bar.setAttribute("aria-label", "Download the app");
    bar.innerHTML = '<img src="/assets/icons/icon-192.png" alt="" width="40" height="40"><div class="app-bar-text"><strong>Download the app</strong><span>Ethan Allen Condos · Free</span></div><button type="button" class="app-bar-get">Get</button><button type="button" class="app-bar-close" aria-label="Not now">&times;</button>';
    document.body.appendChild(bar);
    document.body.classList.add("has-app-bar");
    bar.querySelector(".app-bar-get").addEventListener("click", function () {
      if (deferred) {
        deferred.prompt();
        deferred.userChoice.then(function (c) { if (c.outcome === "accepted") removeBar(); });
        deferred = null;
      } else steps();
    });
    bar.querySelector(".app-bar-close").addEventListener("click", function () { hide(14); });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", show); else show();
})();

/* Installed app on Android: the keyboard slides over the page instead of resizing it. Resizing left a gap that filled
   with the app's background color (purple, to match the logo on the opening screen). The page gets room at the bottom
   while the keyboard is open, and the field being typed in stays above it. */
(function () {
  var vk = navigator.virtualKeyboard;
  if (!vk || !window.matchMedia("(display-mode: standalone), (display-mode: minimal-ui)").matches) return;
  vk.overlaysContent = true;
  var kb = 0;
  function reveal() {
    var f = document.activeElement;
    if (!kb || !f || !f.matches("input,textarea,select,[contenteditable]")) return;
    var r = f.getBoundingClientRect(), bar = document.querySelector(".appbar");
    var top = (bar ? Math.max(0, bar.getBoundingClientRect().bottom) : 0) + 12, bottom = window.innerHeight - kb - 16;
    // A field taller than the space shows from its top.
    var by = r.bottom > bottom ? Math.min(r.bottom - bottom, r.top - top) : r.top < top ? r.top - top : 0;
    if (by) window.scrollBy({ top: by, behavior: "instant" });
  }
  vk.addEventListener("geometrychange", function () {
    kb = vk.boundingRect.height;
    document.body.style.paddingBottom = kb ? kb + "px" : "";
    reveal();
  });
  document.addEventListener("focusin", function () { requestAnimationFrame(reveal); });
})();

/* App opening screen: remove it once it has faded. */
(function () {
  var s = document.getElementById("splash");
  if (!s || !document.documentElement.classList.contains("show-splash")) return;
  try { sessionStorage.setItem("splash", "1"); } catch (e) {}
  s.addEventListener("animationend", function (e) { if (e.target === s) { s.remove(); document.documentElement.classList.remove("show-splash"); } });
  setTimeout(function () { if (s.parentNode) s.remove(); document.documentElement.classList.remove("show-splash"); }, 3000);
})();

// Celebrate button: the footer rider plays once. White and mint confetti falls in one stream that starts
// as a trickle, builds as the horse rears, is heaviest near the end and is gone when the video ends.
// About a third of the pieces are mint green, the site accent. Skipped when reduced motion is preferred.
document.addEventListener("click", (e) => {
  const btn = e.target.closest("[data-confetti]");
  if (!btn || matchMedia("(prefers-reduced-motion: reduce)").matches || document.querySelector(".confetti-layer") || (document.querySelector("video.foot-rider") && !document.querySelector("video.foot-rider").paused)) return;
  const END = 8.7; // seconds: length of the video
  const rider = document.querySelector("video.foot-rider");
  const layer = document.createElement("div");
  layer.className = "confetti-layer";
  layer.setAttribute("aria-hidden", "true");
  const rnd = (a, b) => a + Math.random() * (b - a);
  // One stream: it starts as a trickle and is heaviest near the end.
  // Every piece is off the screen by the time the video ends.
  const STOP = END - 0.2;
  // Each piece crosses the screen in about 3.2 seconds at first, about 2.2 at the end.
  // Released from the start, ever faster, so the stream is building as he rears.
  const S0 = 0.3, S1 = 6.2;
  for (let i = 0; i < 180; i++) {
    const start = i === 0 ? S0 : S0 + (S1 - S0) * Math.cbrt(Math.random());
    const dur = Math.min((3.2 - 1 * ((start - S0) / (S1 - S0))) * rnd(0.9, 1.1), STOP - start);
    const c = document.createElement("i");
    // Small paper strips, not dots: dots read as snow.
    const w = rnd(3, 5);
    c.style.cssText = `left:${rnd(0, 100)}vw;width:${w}px;height:${w * rnd(2, 2.8)}px;animation-duration:${dur}s;animation-delay:${start}s;--dx:${rnd(-70, 70)}px;--sw:${rnd(6, 18) * (Math.random() < 0.5 ? -1 : 1)}px;--rot:${rnd(0.5, 2) * 360 * (Math.random() < 0.5 ? -1 : 1)}deg;--flip:${rnd(0.45, 0.9)}s`;
    if (i % 3 === 0) c.className = "mint";
    layer.appendChild(c);
  }
  // Start the confetti when the video actually starts, so they stay in step.
  const go = () => {
    document.body.appendChild(layer);
    setTimeout(() => layer.remove(), (STOP + 0.3) * 1000);
  };
  if (rider) {
    rider.onended = () => { rider.currentTime = 0; };
    rider.currentTime = 0;
    rider.play().then(go, go);
  } else go();
});

// Tap the footer rider and he walks once.
document.addEventListener("click", (e) => {
  const v = e.target.closest("video.foot-rider");
  if (!v || !v.paused || matchMedia("(prefers-reduced-motion: reduce)").matches) return;
  v.onended = () => { v.currentTime = 0; };
  v.currentTime = 0;
  v.play().catch(() => {});
});

// Correction links carry the page's name, so the form knows which page it's about.
document.querySelectorAll('a[href$="account/corrections"]').forEach((a) => {
  const name = document.title.replace(/\s*[—|-]\s*Ethan Allen Condo.*$/, "").trim();
  if (name) a.href += "?page=" + encodeURIComponent(name);
});

// Citations: every section cited in plain text becomes a link to that section.
(() => {
  const root = document.querySelector("main");
  if (!root) return;
  const base = "../portal/declaration-bylaws", POS = "../portal/docs/2016-12-16-public-offering-statement.pdf#page=";
  const posPage = [0, 1, 2, 3, 4, 5, 5, 5, 7, 8, 10, 10, 11, 12, 12, 12, 13, 13, 14, 14, 14, 14, 14, 15, 15, 15, 15];
  const utArt = { 1: 63, 2: 64, 3: 65, 4: 71, 5: 71, 6: 71, 7: 72, 8: 72, 9: 73, 10: 73 };
  const own = /\/declaration(\.html)?$/.test(location.pathname) ? "decl" : /\/bylaws(\.html)?$/.test(location.pathname) ? "byl" : /\/upper-tier(\.html)?$/.test(location.pathname) ? "ut" : "";
  // What a section number belongs to: the last document named before it.
  const NAMES = /(27A\s+V\.S\.A\.|\b\d+\s+V\.S\.A\.|U\.S\.C\.|C\.F\.R\.|Upper Tier First Amendment|Upper Tier Declaration|Public Offering Statement|Bylaws|(?:EACA )?Declaration)/g;
  const kindOf = (n) => n.startsWith("27A") ? "vsa" : /V\.S\.A/.test(n) ? "" : n === "U.S.C." ? "usc" : n === "C.F.R." ? "cfr" : n.includes("Amendment") ? "uta" : n.startsWith("Upper") ? "ut" : n.startsWith("Public") ? "pos" : n === "Bylaws" ? "byl" : "decl";
  // A number after § or Art., and the rest of its list: "§§ 2.7, 2.8" or "Arts. 4–6".
  const LIST = /(§§?\s*|\bArt(?:s?\.|icles?)\s*)(\d[\w.]*(?:\([\w]+\))*(?:\s*(?:,|–|and)\s*(?:\d[\w.]*(?:\([\w]+\))*|\([\w]+\))(?![\w.]*\s*V\.S\.A))*)/g;
  const href = (kind, num, isArt, title) => {
    const sec = (num.match(/^\d+(?:[.-]\d+)?[a-z]?/) || [""])[0];
    if (kind === "vsa" && /^\d-\d{3}[a-z]?$/.test(sec)) return `https://legislature.vermont.gov/statutes/section/27A/00${sec[0]}/00${sec.slice(2)}`;
    if (kind === "usc" && /^\d{4}/.test(num)) return `https://www.law.cornell.edu/uscode/text/15/${num.match(/^\d{4}[a-z]?/)[0]}`;
    if (kind === "cfr") return `https://www.ecfr.gov/current/title-47/section-${num.match(/^[\d.]+\d/)[0]}`;
    if (kind === "decl" || kind === "byl") {
      if (isArt) return `${base}#${kind}-art${parseInt(num, 10)}`;
      return /^\d+\.\d+/.test(sec) ? `${base}#${kind}-${sec}` : "";
    }
    if (kind === "ut") return utArt[parseInt(num, 10)] ? POS + utArt[parseInt(num, 10)] : "";
    if (kind === "uta") return POS + 81;
    if (kind === "pos" && !isArt) return posPage[parseInt(num, 10)] ? POS + posPage[parseInt(num, 10)] : "";
    return "";
  };
  const skip = "a,h1,h2,h3,summary,script,style,textarea,select,.legal,.legal-toc,.toc";
  const link = () => {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT), nodes = [];
    for (let n; (n = walker.nextNode());) if (/§|\bArt(s?\.|icle)/.test(n.data) && !n.parentElement.closest(skip)) nodes.push(n);
    nodes.forEach((node) => {
      // Text before this node in the same citation or paragraph, to find which document is meant.
      const box = node.parentElement.closest(".cite") || node.parentElement.closest("td,li,p,div") || node.parentElement;
      const range = document.createRange(); range.setStart(box, 0); range.setEnd(node, 0);
      const before = range.toString(), s = node.data, frag = document.createDocumentFragment();
      let last = 0;
      for (const m of s.matchAll(LIST)) {
        const names = (before + s.slice(0, m.index)).match(NAMES);
        const kind = names ? kindOf(names[names.length - 1]) : own;
        const isArt = !m[1].startsWith("§");
        let at = m.index + m[1].length, first = true;
        for (const part of m[2].split(/(\s*(?:,|–|and)\s*)/)) {
          const url = /^\d/.test(part) ? href(kind, part, isArt) : "";
          if (url) {
            const from = first ? m.index : at;
            frag.append(s.slice(last, from));
            const a = document.createElement("a");
            a.href = url; a.textContent = s.slice(from, at + part.length); a.className = "statute";
            if (!url.startsWith(base)) { a.target = "_blank"; a.rel = "noopener"; }
            frag.append(a); last = at + part.length; first = false;
          }
          at += part.length;
        }
      }
      if (last) { frag.append(s.slice(last)); node.replaceWith(frag); }
    });
  };
  let t;
  const watch = new MutationObserver(() => { clearTimeout(t); t = setTimeout(run, 150); });
  const run = () => { watch.disconnect(); link(); watch.observe(root, { childList: true, subtree: true }); };
  run();
})();

// Corrections form on the Contacts page. Sends to account/corrections.
{
  const form = document.getElementById("corrForm");
  if (form && !form.getAttribute("method")) {
    const msg = document.getElementById("corrMsg"), input = document.getElementById("corrShot"), API = "../account/corrections";
    const say = (t, bad) => { msg.textContent = t; msg.className = "issue-msg" + (bad ? " bad" : ""); };
    const from = new URLSearchParams(location.search).get("page");
    if (from) document.getElementById("corrPage").value = from;
    // Shrink big phone screenshots so they fit the server's upload limit.
    const shrink = (f) => new Promise((done) => {
      if (!f || f.size <= 1500000 || !/^image\//.test(f.type) || !HTMLCanvasElement.prototype.toBlob) return done(f);
      const img = new Image(), url = URL.createObjectURL(f);
      img.onload = () => {
        const s = Math.min(1, 2400 / Math.max(img.naturalWidth, img.naturalHeight)), c = document.createElement("canvas");
        c.width = Math.round(img.naturalWidth * s); c.height = Math.round(img.naturalHeight * s);
        c.getContext("2d").drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url);
        c.toBlob((b) => done(b && b.size < f.size ? new File([b], f.name.replace(/\.\w+$/, "") + ".jpg", { type: "image/jpeg" }) : f), "image/jpeg", 0.85);
      };
      img.onerror = () => done(f);
      img.src = url;
    });
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = form.querySelector("button[type=submit]"); btn.disabled = true; say("Sending…");
      try {
        const { csrf } = await (await fetch(API + "?token=1", { credentials: "same-origin" })).json();
        const data = new FormData(form), file = input.files[0];
        if (file) data.set("shot", await shrink(file));
        data.set("csrf", csrf); data.set("action", "send"); data.set("from", "contact");
        const j = await (await fetch(API, { method: "POST", credentials: "same-origin", body: data })).json();
        if (j.error) say(j.error, true); else { form.reset(); say("Thank you. Your report was sent to the site administrator."); }
      } catch (err) { say("That didn’t send. Please reload the page and try again.", true); }
      btn.disabled = false;
    });
  }
}

// "Last reviewed": show the newest date, and let an administrator set it to this month.
{
  const line = document.querySelector("[data-reviewed]");
  if (line) {
    const page = line.dataset.reviewed, date = line.querySelector("span"), API = "../account/reviewed";
    const newer = (d) => { if (d && Date.parse("1 " + d) > Date.parse("1 " + date.textContent)) date.textContent = d; };
    fetch(`${API}?page=${page}`, { credentials: "same-origin" }).then((r) => r.ok ? r.json() : null).then((j) => {
      if (!j) return;
      newer(j.date);
      if (!j.admin) return;
      const b = document.createElement("button");
      b.type = "button"; b.className = "link-btn"; b.textContent = "Update to this month";
      b.addEventListener("click", () => {
        if (!confirm("Have you reviewed this page? Its date will change to this month.")) return;
        fetch(API, { method: "POST", credentials: "same-origin", body: new URLSearchParams({ page, csrf: j.csrf }) })
          .then((r) => r.json().then((x) => { if (!r.ok) throw new Error(x.error); date.textContent = x.date; b.textContent = "Updated"; b.disabled = true; }))
          .catch((e) => alert(e.message || "Something went wrong."));
      });
      line.append(" · ", b);
    }).catch(() => {});
  }
}
