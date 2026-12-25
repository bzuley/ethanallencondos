# EthanAllenCondos.org

Independent homeowner resource for the Ethan Allen Condominium, Essex, Vermont. Not the official HOA website.

## How it works

- `src/pages/*.html`: page content. The first line of each holds its title and description.
- `src/layout.html`: header, navigation, disclaimer and footer shared by every page.
- `data/*.json`: the things that change most often. Edit these to update the site:
  - `documents.json`: document library (put PDFs in `docs/`)
  - `finances.json`: fee history and budget line items (feeds the fee tracker and comparison table)
  - `calendar.json`: meetings, deadlines, recurring schedules
  - `contacts.json`: board members and organization contacts
- `assets/`: stylesheet and script.
- `node build.mjs` builds the site into `dist/` and creates the search index. No packages to install.

Pushing to `main` builds and uploads the site to Namecheap via `.github/workflows/deploy.yml`.

Documents added and approved on the site are copied into `docs/` and `data/documents.json` each night by `.github/workflows/library.yml`, which then publishes the site. To run it sooner: Actions, Library, Run workflow. Fetch `main` before pushing, since this job commits to it.

## Coming-soon mode

While the file `COMING_SOON` exists in the repo root, the live site shows only `src/coming-soon.html`. Delete `COMING_SOON` to publish the full site.

## One-time setup

1. In cPanel, **FTP Accounts**: create an account whose directory is the `ethanallencondos.org` document root.
2. In this repo on GitHub, **Settings → Secrets and variables → Actions**: add `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD` for that account.

## Editorial standards

Neutral, factual language. Cite the original documents and Vermont statutes. Label each statement as Vermont law, association document, or practice. Mark missing information with `<p class="missing">…</p>` rather than guessing. Never publish homeowners' private information.
