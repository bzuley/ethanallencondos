// Builds the static site into dist/.
// src/pages holds the public front page; src/portal holds the member portal, built into portal/.
// Each page starts with a comment holding its title and description:
//   <!-- title: Finances | description: Budgets, fees and reserves -->
// Informational pages also carry "| reviewed: December 2026". Change it only after reviewing the page.
// No dependencies: run with `node build.mjs`.
import { createHash } from "node:crypto";
import { readFileSync, writeFileSync, mkdirSync, readdirSync, cpSync, rmSync, existsSync } from "node:fs";

// Pages in src/pages are public (only the front page). Pages in src/portal are the
// member portal, built into portal/. On the server, portal/.htaccess sends every portal
// request through portal/gate.php (from src/gate), which serves files only to signed-in
// members. Member sign-in, account requests and admin pages are PHP in src/account,
// built into account/ with a page shell (account/_shell.html) made from the layout.
// Background photo for each portal page's title band (files in assets/img; CSS url() paths
// in custom properties resolve against assets/site.css, hence "img/...").
const BANDS = {
  "index.html": "chickadees-snow", "guide.html": "brick-house-sunlit", "governance.html": "tower-moonlit",
  "finances.html": "cardinal-snow", "fees.html": "red-maple-autumn", "maintenance.html": "water-main-crew-soft", "participation.html": "orange-lilies", "upper-tier.html": "sunset-brick-hall",
  "documents.html": "little-library", "calendar.html": "vermont-winter-evening", "schedule.html": "chapel-evening", "contact.html": "chickadee-autumn",
  "faq.html": "honeybee-daylily", "bylaws.html": "forest-stream", "search.html": "spring-flowers", "history.html": "cavalry", "directory.html": "garden-path-hostas", "issues.html": "golden-beech", "first-week.html": "robin", "declaration.html": "winter-night-brick", "declaration-bylaws.html": "stables-blue-sky", };
// Photos that need a different part showing when a wide screen crops them.
const BAND_POS = { "chickadee-autumn": "center 25%" };
const NAV_ICONS = {
  home: '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
  money: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M6 12h.01M18 12h.01"/>',
  meet: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 15l2.5 2.5L16 13"/>',
  rules: '<path d="M12 3v18M5 21h14M7 7h10M7 7l-3 7a3 3 0 0 0 6 0L7 7zM17 7l-3 7a3 3 0 0 0 6 0l-3-7z"/>',
  board: '<circle cx="9" cy="8" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M15 14.5c3 0 6 1.8 6 5"/>',
  help: '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .9-1 1.7M12 17h.01"/>',
};
// The dashboard, then five topics. The menu and the dashboard's "Find your way" tiles are both made from this list.
const PORTAL_NAV = [
  ["index.html", "Dashboard"],
  { icon: "home", label: "Your home", links: [["guide.html", "Homeowner guide"], ["maintenance.html", "Maintenance and repairs"], ["directory.html", "Service directory"], ["calendar.html", "Calendar"], ["history.html", "History"]] },
  { icon: "money", label: "Money", links: [["finances.html", "Budgets"], ["fees.html", "Dues and fee history"]] },
  { icon: "meet", label: "Meetings and voting", links: [["schedule.html", "Meeting schedule"], ["participation.html", "Take part"], ["issues.html", "Owner Forum"]] },
  { icon: "rules", label: "Rules and who decides", links: [["governance.html", "EACA Governance"], ["declaration-bylaws.html", "Declaration and Bylaws"], ["declaration.html", "Declaration, explained"], ["bylaws.html", "Bylaws, explained"], ["upper-tier.html", "Upper Tier Governance"]] },
  { icon: "help", label: "Help and records", links: [["first-week.html", "New homeowner orientation"], ["documents.html", "Document library"], ["contact.html", "Contacts"]] },
];
// Restricted owners: the same menu with only these pages.
const LIMITED = ["index.html", "guide.html", "first-week.html", "directory.html", "calendar.html", "schedule.html", "declaration-bylaws.html", "documents.html"];
const LIMITED_NAV = PORTAL_NAV.map((x) => Array.isArray(x) ? (LIMITED.includes(x[0]) ? x : null) : { ...x, links: x.links.filter(([h]) => LIMITED.includes(h.split("#")[0])) })
  .filter((x) => x && (Array.isArray(x) || x.links.length));
const both = (f) => `<!--full-->${f(PORTAL_NAV)}<!--/full--><!--lim-->${f(LIMITED_NAV)}<!--/lim-->`;
const navIcon = (k) => `<svg viewBox="0 0 24 24" aria-hidden="true">${NAV_ICONS[k]}</svg>`;
// Menu: each topic opens to show its pages. The topic holding the current page starts open, and its first link to that page is marked current.
const navHtml = (prefix, here, list = PORTAL_NAV) => list.map((x) => {
  const a = ([href, label], mark) => `<a href="${prefix + href}"${mark ? ' aria-current="page"' : ""}>${label}</a>`;
  if (Array.isArray(x)) return a(x, x[0] === here);
  const i = x.links.findIndex(([h]) => h.split("#")[0] === here);
  return `<details${i >= 0 ? " open" : ""}><summary>${navIcon(x.icon)}${x.label}</summary>${x.links.map((l, k) => a(l, k === i)).join("")}</details>`;
}).join("");
// Dashboard tiles: the same five topics, with their pages listed.
const topicTiles = (list = PORTAL_NAV) => '<div class="topics">\n' + list.filter((x) => !Array.isArray(x)).map((x) =>
  `<div class="topic"><h3>${navIcon(x.icon)}${x.label}</h3><ul class="key-docs">${x.links.map(([h, l]) => `<li><a href="${h}"><strong>${l}</strong></a></li>`).join("")}</ul></div>`
  // After Rules and who decides, a tile for the EACA Board: each position with who holds it, linked to what the position does. Not for restricted owners.
  + (x.icon === "rules" && list === PORTAL_NAV ? `\n<div class="topic"><h3>${navIcon("board")}EACA Board</h3><ul id="gBoard" class="key-docs"><li>…</li></ul><a class="glance-more" href="contact.html#board">Contact the EACA Board <span aria-hidden="true">→</span></a></div>` : "")).join("\n") + "\n</div>";

// Version stylesheet and script URLs by content, so browsers fetch new copies after each change.
const ver = (f) => createHash("sha1").update(readFileSync(f)).digest("hex").slice(0, 8);
// App icons carry a version too, so a new icon replaces the old one on phones.
const iconVer = (t) => t.replace(/assets\/icons\/([\w-]+\.png)/g, (m, f) => `${m}?v=${ver(`assets/icons/${f}`)}`);
const jsVer = createHash("sha1").update(iconVer(readFileSync("assets/site.js", "utf8"))).digest("hex").slice(0, 8);
const layout = iconVer(readFileSync("src/layout.html", "utf8"))
  .replace("assets/site.css", `assets/site.css?v=${ver("assets/site.css")}`)
  .replace("assets/site.js", `assets/site.js?v=${jsVer}`);
rmSync("dist", { recursive: true, force: true });
mkdirSync("dist", { recursive: true });

// While a file named COMING_SOON exists in the repo root, the domain shows only the
// coming-soon page, and the full site is built into a private, unindexed preview
// folder named by the "preview=" line in that file. Delete COMING_SOON to launch.
let OUT = "dist";
let preview = false;
if (existsSync("COMING_SOON")) {
  cpSync("src/coming-soon.html", "dist/index.html");
  cpSync(".htaccess", "dist/.htaccess");
  const token = (readFileSync("COMING_SOON", "utf8").match(/^preview=([a-z0-9]+)$/m) || [])[1];
  if (!token) { console.log("Built coming-soon page only."); process.exit(0); }
  OUT = `dist/preview-${token}`;
  preview = true;
  mkdirSync(OUT, { recursive: true });
  writeFileSync(`${OUT}/.htaccess`, '<IfModule mod_headers.c>\n  Header set X-Robots-Tag "noindex, nofollow"\n</IfModule>\n');
}

const strip = (html) =>
  html.replace(/<script[\s\S]*?<\/script>/g, " ").replace(/<[^>]+>/g, " ")
    .replace(/&nbsp;/g, " ").replace(/&amp;/g, "&").replace(/&[a-z#0-9]+;/g, " ")
    .replace(/\s+/g, " ").trim();

// Vermont statute citations link to the official text on the Legislature's website.
// "§ 3-122" (27A V.S.A., the Common Interest Ownership Act) -> statutes/section/27A/003/00122;
// "27 V.S.A. §§ 1331" (the older Condominium Ownership Act) -> statutes/section/27/015/01331.
// Only text outside tags and outside existing links is changed.
const VT = "https://legislature.vermont.gov/statutes/";
const vtLink = (href, text) => `<a class="statute" href="${VT}${href}" target="_blank" rel="noopener">${text}</a>`;
const linkStatutes = (html) => {
  let inLink = 0;
  return html.split(/(<[^>]+>)/).map((part) => {
    if (part.startsWith("<")) {
      if (/^<a[\s>]/i.test(part)) inLink++;
      else if (/^<\/a>/i.test(part)) inLink = Math.max(0, inLink - 1);
      return part;
    }
    if (inLink || !/§|[Ss]ection|V\.S\.A\./.test(part)) return part;
    let t = part.replace(/(?<![\d\w.-])([1-6])-(\d{3})(?![\d\w])/g, (m, a, n) => vtLink(`section/27A/00${a}/00${n}`, m));
    if (/27 V\.S\.A\./.test(t)) {
      t = t.replace(/(?<![\d\w.-])(13\d\d)(?![\d\w])/g, (m) => vtLink(`section/27/015/0${m}`, m))
        .replace(/27 V\.S\.A\. chapter 15/g, (m) => vtLink("chapter/27/015", m));
    }
    return t;
  }).join("");
};

const index = [];
const KEY = [
  ["fed", "Federal law", "required by federal statute or rule"],
  ["law", "Vermont law", "required by Vermont statute"],
  ["town", "Town of Essex", "required by Town code or zoning"],
  ["doc", "EACA documents", "set by the EACA Declaration, Bylaws or rules"],
  ["practice", "Practice", "how things are customarily done, not a legal requirement"],
];
const render = (dir, file, portal) => {
  const raw = readFileSync(`${dir}/${file}`, "utf8");
  const m = raw.match(/^<!--\s*title:\s*(.*?)\s*\|\s*description:\s*(.*?)\s*(?:\|\s*reviewed:\s*(.*?)\s*)?-->/);
  if (!m) throw new Error(`${dir}/${file}: missing title/description comment`);
  const [, title, description, reviewed] = m;
  let body = linkStatutes(raw.slice(m[0].length));
  body = body.replace("<!--TOPICS-->", () => both(topicTiles));
  // One source-label key on every page. It lists only the labels the page uses,
  // in a fixed order, and is left out when the page cites a single level.
  body = body.replace(/<p class="key">[\s\S]*?<\/p>\n?/, "<!--KEY-->");
  {
    const used = KEY.filter(([cls]) => body.includes(`class="label ${cls}"`));
    const key = used.length > 1 ? `<p class="key">${used.map(([cls, name, means]) => `<span class="label ${cls}">${name}</span> ${means}`).join(" · ")}</p>\n` : "";
    body = body.replace("<!--KEY-->", () => key);
  }
  // The front page chart of CHT, EACA and the EACA Board, reused inside the portal.
  body = body.replace("<!--ORG-CHART-->", () => linkStatutes(readFileSync("src/pages/index.html", "utf8").match(/<figure class="org"[\s\S]*?<\/figure>/)[0].replace("parking, sidewalks,", "parking, sidewalk winter care,")));
  // In-page search in the header, for long reference pages.
  const SEARCH = { "guide.html": ["Search the homeowner guide", "chapter"], "declaration-bylaws.html": ["Search the Declaration and Bylaws", "article"], "faq.html": ["Search questions and answers", "section"], "governance.html": ["Search governance", "section"], "maintenance.html": ["Search maintenance", "section"], "directory.html": ["Search the directory", "section"], "bylaws.html": ["Search the Bylaws", "article"] };
  if (portal && SEARCH[file]) {
    const [ph, unit] = SEARCH[file];
    const form = `\n<form class="search search-page page-search hero-search" role="search" data-unit="${unit}" onsubmit="return false"><label for="pageQ" class="sr">${ph}</label><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="pageQ" type="search" placeholder="${ph}" autocomplete="off"></form>\n<p id="pageCount" class="guide-count" aria-live="polite"></p>`;
    body = body.replace(/(<p[^>]*class="lede"[^>]*>[\s\S]*?<\/p>)/, `$1${form}`);
  }
  // Portal pages with more than three sections get an "In this section" list of links, built from the section headings.
  if (portal && !["index.html", "declaration-bylaws.html"].includes(file)) {
    const heads = [...body.matchAll(/<section[^>]*\bid="([^"]+)"[^>]*>\s*<h2>([\s\S]*?)<\/h2>/g)];
    // Keep the list where the page puts it; otherwise it goes before the first section.
    const tocRe = /(<p class="toc-label">[^<]*<\/p>\s*)?<ul class="toc">[\s\S]*?<\/ul>\s*/;
    const had = tocRe.test(body);
    if (had) body = body.replace(tocRe, "<!--TOC-->");
    const toc = heads.length > 3 ? `<p class="toc-label">In this section</p>\n<ul class="toc">\n${heads.map(([, id, h]) => `  <li><a href="#${id}">${h.replace(/<[^>]+>/g, "").trim()}</a></li>`).join("\n")}\n</ul>\n\n` : "";
    body = had ? body.replace("<!--TOC-->", toc) : body.replace(/<section\b/, toc + "<section");
  }
  // Portal pages open with a full-width header: the title and lede over a softened photo.
  if (portal) body = body.replace(/^\s*(<h1>[\s\S]*?<\/h1>\s*<p[^>]*class="lede"[^>]*>[\s\S]*?<\/p>(?:\s*<form class="[^"]*hero-search[\s\S]*?<\/form>\s*<p id="pageCount"[^>]*><\/p>)?)/, (_, head) => {
    const img = BANDS[file] || "brick-homes-spring";
    return `\n<header class="hero hero-page"><div class="hero-photo"><picture><source media="(max-width: 800px)" srcset="../assets/img/${img}-800.webp"><img src="../assets/img/${img}-1600.webp" alt=""${BAND_POS[img] ? ` style="object-position:${BAND_POS[img]}"` : ""} fetchpriority="high"></picture></div><div class="hero-text">${head}</div></header>${reviewed ? `\n<p class="cite" data-reviewed="${file.replace(".html", "")}">Last reviewed <span>${reviewed}</span></p>` : ""}`;
  });
  // Drawer menu: Home and Member portal, then the portal's pages under a label.
  const pre = portal ? "" : "portal/";
  const here = portal ? file : (file === "index.html" ? "../index.html" : "");
  const nav = (portal ? both((l) => navHtml(pre, here, l)) : navHtml(pre, here)) +
    '<a class="nav-signout" href="../account/logout"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>Sign out</a>';
  let html = layout
    .replaceAll("{{title}}", !portal && file === "index.html" ? "Ethan Allen Condos — An Independent Homeowner Resource" : `${title} — Ethan Allen Condos`)
    .replaceAll("{{description}}", description)
    .replaceAll("{{root}}", portal ? "../" : "")
    .replaceAll("{{portal}}", portal ? "" : "portal/")
    .replace("{{robots}}", portal || preview ? '\n<meta name="robots" content="noindex, nofollow">' : "")
    .replace("{{bodyclass}}", portal ? `portal sec-${file.replace(".html", "")}` : "public")
    .replace("{{nav}}", nav)
    .replace("{{content}}", body);
  // The public front page has no menu: everything else is behind the member portal login.
  if (!portal) html = html.replace(/<!--menu-->[\s\S]*?<!--\/menu-->/g, "");
  else html = html.replace(/<!--\/?menu-->/g, "");
  writeFileSync(`${portal ? `${OUT}/portal` : OUT}/${file}`, cleanUrls(html));
  if (!portal) return;
  // Search index (portal only): one entry per page section (each <section id="...">), plus the page itself.
  const sections = [...body.matchAll(/<section[^>]*id="([^"]+)"[^>]*>([\s\S]*?)<\/section>/g)];
  if (sections.length === 0) index.push({ url: cleanUrl(file), title, text: strip(body) });
  for (const [, id, inner] of sections) {
    const h = inner.match(/<h2[^>]*>([\s\S]*?)<\/h2>/);
    index.push({ url: cleanUrl(`${file}#${id}`), title: `${title}: ${h ? strip(h[1]) : id}`, text: strip(inner) });
  }
};
// Addresses without ".html": "finances.html#x" becomes "finances#x", "index.html" becomes "./".
const cleanUrl = (u) => u.replace(/^((?:[^"#?:]*\/)?)([A-Za-z0-9_-]+)\.html(?=$|[#?])/, (m, dir, name) => name === "index" ? (dir || "./") : dir + name);
const cleanUrls = (html) => html.replace(/\b(href|action)="(?![a-z]+:|\/\/)([^"]*)"/g, (m, attr, u) => `${attr}="${cleanUrl(u)}"`);
mkdirSync(`${OUT}/portal`, { recursive: true });
for (const f of readdirSync("src/pages").filter((f) => f.endsWith(".html")).sort()) render("src/pages", f, false);
for (const f of readdirSync("src/portal").filter((f) => f.endsWith(".html")).sort()) render("src/portal", f, true);

// Documents are searchable too.
const docs = JSON.parse(readFileSync("data/documents.json", "utf8"));
for (const d of docs.documents) {
  index.push({ url: `documents?q=${encodeURIComponent(d.title)}`, title: `Document: ${d.title}`, text: `${d.call || ""} ${d.category} ${d.date || ""} ${d.summary || ""}` });
}

writeFileSync(`${OUT}/portal/search-index.json`, JSON.stringify(index));
// Member accounts: PHP pages plus a shell made from the layout (title and content filled in by PHP).
cpSync("src/account", `${OUT}/account`, { recursive: true });
cpSync("src/gate", `${OUT}/portal`, { recursive: true });
writeFileSync(`${OUT}/account/_shell.html`, cleanUrls(layout
  .replaceAll("{{title}}", "<!--title-->").replaceAll("{{description}}", "Ethan Allen Condos member sign-in")
  .replaceAll("{{root}}", "../").replaceAll("{{portal}}", "../portal/")
  .replace("{{robots}}", '\n<meta name="robots" content="noindex, nofollow">').replace("{{bodyclass}}", "account")
  .replace(/<!--menu-->[\s\S]*?<!--\/menu-->/g, "").replace("{{content}}", "<!--content-->")));
// Signed-in account pages (notifications, password, admin) get the portal menu.
writeFileSync(`${OUT}/account/_shell-member.html`, cleanUrls(layout
  .replaceAll("{{title}}", "<!--title-->").replaceAll("{{description}}", "Ethan Allen Condos member account")
  .replaceAll("{{root}}", "../").replaceAll("{{portal}}", "../portal/")
  .replace("{{robots}}", '\n<meta name="robots" content="noindex, nofollow">').replace("{{bodyclass}}", "account portal")
  .replace("{{nav}}", both((l) => navHtml("../portal/", "", l)))
  .replace(/<!--\/?menu-->/g, "").replace("{{content}}", "<!--content-->")));
cpSync("assets", `${OUT}/assets`, { recursive: true });
for (const dir of ["data", "docs"]) if (existsSync(dir)) cpSync(dir, `${OUT}/portal/${dir}`, { recursive: true });
if (!preview) for (const f of [".htaccess", "robots.txt"]) if (existsSync(f)) cpSync(f, `dist/${f}`);
// Installable app: manifest and service worker at the site root.
if (!preview) {
  writeFileSync("dist/manifest.webmanifest", iconVer(readFileSync("pwa/manifest.webmanifest", "utf8")));
  writeFileSync("dist/assets/site.js", iconVer(readFileSync("assets/site.js", "utf8")));
  writeFileSync("dist/sw.js", iconVer(readFileSync("pwa/sw.js", "utf8")).replace("__VERSION__", createHash("sha1").update(["assets/site.css", "assets/site.js", ...readdirSync("assets/icons").map((f) => `assets/icons/${f}`)].map((f) => readFileSync(f)).join("|")).digest("hex").slice(0, 10)));
}
console.log(`Built ${readdirSync(OUT).filter((f) => f.endsWith(".html")).length} public and ${readdirSync(`${OUT}/portal`).filter((f) => f.endsWith(".html")).length} portal pages, ${index.length} search entries.`);
