// Copies documents approved on the site into docs/ and data/documents.json.
// Usage: node scripts/import-library.mjs <folder>          adds them (folder holds index.json and the files)
//        node scripts/import-library.mjs <folder> --list   prints the files still to fetch
// Run by .github/workflows/library.yml. Everything in index.json is checked, and anything odd is skipped.
import { readFileSync, writeFileSync, existsSync, statSync, copyFileSync } from "node:fs";

const [dir, flag] = process.argv.slice(2);
const FILE = "data/documents.json";
const text = readFileSync(FILE, "utf8"), data = JSON.parse(text);
const TYPES = ["pdf", "doc", "docx", "xlsx", "pptx", "png", "jpg", "jpeg", "webp", "txt", "csv"];
const str = (v, max) => typeof v === "string" && v.length <= max && !/[\u0000-\u001f]/.test(v);
const have = new Set(data.documents.map((d) => d.lib).filter(Boolean)), calls = new Set(data.documents.map((d) => d.call).filter(Boolean));

const todo = (JSON.parse(readFileSync(`${dir}/index.json`, "utf8")).documents || []).filter((x) => {
  if (have.has(x.lib)) return false;
  const m = /^([A-Za-z0-9_-]{6,64})\.([a-z]+)$/.exec(x.stored);
  const ok = m && m[1] === x.lib && TYPES.includes(m[2]) && str(x.title, 160) && x.title && data.categories.includes(x.category)
    && /^\d{4}-\d{2}-\d{2}$/.test(x.date) && /^\d{4}-\d{2}-\d{2}$/.test(x.added) && str(x.call, 40) && str(x.creator, 80) && str(x.source, 120);
  if (!ok) console.error("Skipped an entry that doesn't look right.");
  return ok;
});
if (flag === "--list") { for (const x of todo) console.log(x.stored); process.exit(); }

let n = Math.max(0, ...data.documents.map((d) => Number(String(d.id).slice(1)) || 0));
const added = [], copies = [], taken = new Set();
for (const x of todo) {
  const from = `${dir}/${x.stored}`;
  if (!existsSync(from) || !statSync(from).size) { console.error("Skipped a file that didn't arrive."); continue; }
  if (x.call && calls.has(x.call)) { console.error(`Skipped: ${x.call} is already used.`); continue; }
  const ext = x.stored.split(".").pop();
  const slug = x.title.normalize("NFKD").replace(/[^\w\s-]/g, "").trim().toLowerCase().replace(/[\s_-]+/g, "-").slice(0, 60).replace(/-$/, "") || "document";
  let name = `${x.date}-${slug}.${ext}`;
  for (let k = 2; existsSync(`docs/${name}`) || taken.has(name); k++) name = `${x.date}-${slug}-${k}.${ext}`;
  taken.add(name);
  copies.push([from, `docs/${name}`]);
  const doc = { id: `d${String(++n).padStart(3, "0")}`, call: x.call, covers: "", category: x.category, title: x.title, date: x.date, file: `docs/${name}`, summary: "", source: x.source, added: x.added, lib: x.lib };
  if (x.creator) doc.creator = x.creator;
  if (x.call) calls.add(x.call);
  added.push(doc);
}
if (added.length) {
  // Add the entries at the end of the list and leave the rest of the file exactly as it is.
  const end = '\n  ],\n  "records"', at = text.indexOf(end);
  if (at < 0 || text.indexOf(end, at + 1) >= 0) throw new Error("Couldn't find the end of the list in documents.json. Nothing was saved.");
  const out = text.slice(0, at) + added.map((d) => ",\n    " + JSON.stringify(d, null, 2).replace(/\n/g, "\n    ")).join("") + text.slice(at);
  const check = JSON.parse(out);
  if (JSON.stringify(check) !== JSON.stringify({ ...data, documents: [...data.documents, ...added] })) throw new Error("documents.json didn't come out as expected. Nothing was saved.");
  for (const [a, b] of copies) copyFileSync(a, b);
  writeFileSync(FILE, out);
}
console.log(`Added ${added.length} document${added.length === 1 ? "" : "s"}.`);
