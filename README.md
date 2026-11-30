# Fox Valley Daily Digest — splash site

A static download page for the daily Batavia, Geneva, and St. Charles digest.

## Local preview

```bash
cd /workspace/fox-valley-site
python3 -m http.server 8080
```

Then open http://127.0.0.1:8080/

## Daily publish

After the pipeline writes a new PDF under `/workspace/fox-valley-digest/reports/`, run:

```bash
/workspace/fox-valley-site/publish.sh
```

The script publishes only the newest edition per date from the reports folder (highest version wins — so a `-v2` beats the unversioned file for the same day). Older same-date PDFs are skipped, and any leftover copies are removed from `archive/`. Superseded reports can be kept in `reports/superseded/` so they are not published. It copies the selected PDFs into `archive/`, sets the newest as `latest.pdf`, regenerates `manifest.json`, and refreshes `images/edition-cover.jpg` when `reports/preview/cover.png` exists.

### Section pages

`publish.sh` also runs `/workspace/fox-valley-digest/build_web.py`, which writes nine static HTML pages into `sections/` from the same data the PDF is built from: `impacts.html`, `city-business.html`, `city-events.html`, `trending-news.html`, `local-business.html`, `schools.html`, `parks.html`, `library.html`, `forest-preserve.html`. Each page has the site nav, a header in the card's color, the edition date, Batavia / Geneva / St. Charles blocks (anchors `#batavia`, `#geneva`, `#st-charles`; Impacts also has `#daily-life`, Forest Preserve is one shared `#fox-valley` block), every item linked to its source, an empty state per city, previous/next section links, and a PDF download link. They need no JavaScript (`js/section.js` only runs the mobile menu).

The homepage cards in `index.html` link to these pages with static hrefs; `js/main.js` no longer rewrites them. Styles live at the end of `css/styles.css` ("Section pages"). When you change CSS, bump `?v=` in `index.html` and `ASSET_V` in `build_web.py` together.

`manifest.json` still records `latest.sections` (PDF start pages) and `latest.webPages` (page URL and item count per section). It is only rewritten when something other than its `generated` timestamp changes.

## Comment form

Configured in `js/config.js`:

- `FORM_ENDPOINT` — FormSubmit AJAX URL
- `OWNER_EMAIL` — same inbox, used for the mailto fallback if the AJAX request fails

The first real submission causes FormSubmit to email a one-time activation link to that inbox. Confirm it before comments will be delivered. This site does not submit the form for you.

Open Graph, Twitter, and canonical URLs in `index.html` (and `SITE_URL` in `js/config.js`) are set to the live custom domain:

https://foxvalleydailydigest.com/

The site is hosted on Hostinger. The temporary address https://faithful-olivedrab-duck-36.hostingersite.com/ 301-redirects to the custom domain. The GitHub Pages copy at https://pr7928.github.io/fox-valley-daily-digest/ stays in sync and redirects visitors to the custom domain.

## Deploy command

After `publish.sh` has updated `latest.pdf`, `archive/`, `manifest.json`, `sections/`, and the edition cover, run:

```bash
/workspace/fox-valley-site/publish.sh && /workspace/fox-valley-site/deploy.sh
```

`deploy.sh` is safe to run unattended (no prompts, no force-push, no printed tokens). If nothing changed, it exits 0 and does nothing. When there are changes it:

1. Commits only the files the daily publish step updates, then pushes them to `main` (which updates GitHub Pages).
2. Uploads only those changed files (`latest.pdf`, new files under `archive/`, `manifest.json`, `sections/*.html`, and edition covers) to Hostinger over TUS, using `.hostinger/site.json` for the target site. If that upload fails, it falls back to a full static-archive redeploy of the public site.

Hostinger Git auto-deploy from this repository is not enabled yet: there is no active Git installation on the hosting account. To turn it on, connect GitHub once in hPanel under Websites → Manage → Advanced → Git. Direct Hostinger uploads from `deploy.sh` already work without that step.
