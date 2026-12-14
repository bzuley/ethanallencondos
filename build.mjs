// Builds the static site into dist/.
// Each page in src/pages/*.html starts with a comment holding its title and description:
//   <!-- title: Finances | description: Budgets, fees and reserves -->
// The layout in src/layout.html wraps every page, so navigation stays identical site-wide.
// No dependencies: run with `node build.mjs`.
import { readFileSync, writeFileSync, mkdirSync, readdirSync, cpSync, rmSync, existsSync } from "node:fs";

const NAV = [
  ["index.html", "Home"],
  ["guide.html", "Homeowner guide"],
  ["governance.html", "Governance"],
  ["finances.html", "Finances"],
  ["maintenance.html", "Maintenance"],
  ["participation.html", "Participation"],
  ["documents.html", "Document library"],
  ["calendar.html", "Calendar"],
  ["contact.html", "Contact"],
  ["faq.html", "Q&A"],
];

const layout = readFileSync("src/layout.html", "utf8");
rmSync("dist", { recursive: true, force: true });
mkdirSync("dist", { recursive: true });

// While a file named COMING_SOON exists in the repo root, publish only the
// coming-soon page. Delete that file to publish the full site.
if (existsSync("COMING_SOON")) {
  cpSync("src/coming-soon.html", "dist/index.html");
  cpSync(".htaccess", "dist/.htaccess");
  console.log("Built coming-soon page only (delete COMING_SOON to publish the full site).");
  process.exit(0);
}

const strip = (html) =>
  html.replace(/<script[\s\S]*?<\/script>/g, " ").replace(/<[^>]+>/g, " ")
    .replace(/&nbsp;/g, " ").replace(/&amp;/g, "&").replace(/&[a-z#0-9]+;/g, " ")
    .replace(/\s+/g, " ").trim();

const index = [];
for (const file of readdirSync("src/pages").filter((f) => f.endsWith(".html")).sort()) {
  const raw = readFileSync(`src/pages/${file}`, "utf8");
  const m = raw.match(/^<!--\s*title:\s*(.*?)\s*\|\s*description:\s*(.*?)\s*-->/);
  if (!m) throw new Error(`${file}: missing title/description comment`);
  const [, title, description] = m;
  const body = raw.slice(m[0].length);
  const nav = NAV.map(([href, label]) =>
    `<a href="${href}"${href === file ? ' aria-current="page"' : ""}>${label}</a>`).join("");
  const html = layout
    .replaceAll("{{title}}", file === "index.html" ? "Ethan Allen Condos — An Independent Homeowner Resource" : `${title} — Ethan Allen Condos`)
    .replaceAll("{{description}}", description)
    .replace("{{nav}}", nav)
    .replace("{{content}}", body);
  writeFileSync(`dist/${file}`, html);

  // Search index: one entry per page section (each <section id="...">), plus the page itself.
  const sections = [...body.matchAll(/<section[^>]*id="([^"]+)"[^>]*>([\s\S]*?)<\/section>/g)];
  if (sections.length === 0) index.push({ url: file, title, text: strip(body) });
  for (const [, id, inner] of sections) {
    const h = inner.match(/<h2[^>]*>([\s\S]*?)<\/h2>/);
    index.push({ url: `${file}#${id}`, title: `${title}: ${h ? strip(h[1]) : id}`, text: strip(inner) });
  }
}

// Documents are searchable too.
const docs = JSON.parse(readFileSync("data/documents.json", "utf8"));
for (const d of docs.documents) {
  index.push({ url: `documents.html?q=${encodeURIComponent(d.title)}`, title: `Document: ${d.title}`, text: `${d.category} ${d.date || ""} ${d.summary || ""}` });
}

writeFileSync("dist/search-index.json", JSON.stringify(index));
for (const dir of ["assets", "data", "docs"]) if (existsSync(dir)) cpSync(dir, `dist/${dir}`, { recursive: true });
for (const f of [".htaccess", "robots.txt"]) if (existsSync(f)) cpSync(f, `dist/${f}`);
console.log(`Built ${readdirSync("dist").filter((f) => f.endsWith(".html")).length} pages, ${index.length} search entries.`);
