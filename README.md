# Fox Valley Daily Digest — splash site

A static news site for the daily Batavia, Geneva, and St. Charles digest, plus the weekend newsletter signup and archive (`newsletter.html`, `newsletter/archive/`). Since Nov 30, 2026 the site hosts no PDFs; the daily PDF stays in the pipeline's `reports/` and goes to Paul in chat. Brand: the River Fox logo (`images/brand/`) and the tagline “Three towns. One river. Every morning.”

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

The script reads the newest edition per date from the reports folder (highest version wins) to build the section pages and `manifest.json`. It does **not** copy any PDF to the site, and it deletes any leftover local `latest.pdf` or `archive/*.pdf`.

### Section pages

`publish.sh` also runs `/workspace/fox-valley-digest/build_web.py`, which writes ten static HTML pages into `sections/` from the same data the PDF is built from: `impacts.html`, `city-business.html`, `city-events.html`, `trending-news.html`, `local-business.html`, `schools.html`, `parks.html`, `library.html`, `forest-preserve.html`, plus `attractions.html` (downtown places from `data/attractions.yaml`, not part of the PDF). Each page has the site nav, a header in the card's color, the edition date, Batavia / Geneva / St. Charles blocks (anchors `#batavia`, `#geneva`, `#st-charles`; Impacts also has `#daily-life`, Forest Preserve is one shared `#fox-valley` block), every item linked to its source, an empty state per city, previous/next section links, and a PDF download link. They need no JavaScript (`js/section.js` only runs the mobile menu).

The homepage cards in `index.html` link to these pages with static hrefs; `js/main.js` no longer rewrites them. Styles live at the end of `css/styles.css` ("Section pages"). When you change CSS, bump `?v=` in `index.html` and `ASSET_V` in `build_web.py` together.

`manifest.json` still records `latest.sections` (PDF start pages) and `latest.webPages` (page URL and item count per section). It is only rewritten when something other than its `generated` timestamp changes.

### Generated homepage, photos, graphics and SEO

`build_web.py` and its helpers (`web_media.py`, `web_graphics.py`, `web_seo.py` in the pipeline folder) also generate these files each morning:

- `index.html` regions between `<!-- FV:HEAD -->`, `FV:TODAY`, `FV:CITIES`, `FV:CREDITS` markers. These cover the meta/OG/JSON-LD head, the "Today's top stories" strip, the city cards and the photo credits. Don't hand-edit inside the markers.
- `images/stories/YYYY-MM-DD/` (credited source photos, 640/320 px WebP) and `images/og/` (1200×630 share images: `latest.jpg`, dated copies, `sections/<slug>.jpg`). Both are gitignored and pruned after about 14 days. Photos from Tri-Cities Central (tricitiescentral.com and its subdomains) are never used, even with credit; those stories get a city file photo instead.
- `images/city/` (licensed Wikimedia Commons city photos), `images/maps/gas-stations.webp` (OSM-based station map), `data/gas-history.json`, `robots.txt`, `sitemap.xml`.

Favicons (`images/favicon.svg`, `favicon-32/48.png`, `apple-touch-icon.png`, `icon-192/512.png`, `/favicon.ico`) are the River Fox icon.

## Comment form

Configured in `js/config.js`:

- `FORM_ENDPOINT` — FormSubmit AJAX URL
- `OWNER_EMAIL` — same inbox, used for the mailto fallback if the AJAX request fails

The first real submission causes FormSubmit to email a one-time activation link to that inbox. Confirm it before comments will be delivered. This site does not submit the form for you.

Open Graph, Twitter, and canonical URLs in `index.html` (and `SITE_URL` in `js/config.js`) are set to the live custom domain:

https://foxvalleydailydigest.com/

The site is hosted on Hostinger. The temporary address https://faithful-olivedrab-duck-36.hostingersite.com/ 301-redirects to the custom domain. The GitHub Pages copy at https://pr7928.github.io/fox-valley-daily-digest/ stays in sync and redirects visitors to the custom domain.

## Deploy command

After `publish.sh` has updated `manifest.json`, `sections/`, the homepage regions and the edition cover, run:

```bash
/workspace/fox-valley-site/publish.sh && /workspace/fox-valley-site/deploy.sh
```

`deploy.sh` is safe to run unattended (no prompts, no force-push, no printed tokens). If nothing changed, it exits 0 and does nothing. When there are changes it:

1. Commits only the files the daily publish step updates, then pushes them to `main` (which updates GitHub Pages).
2. Uploads only the changed files to Hostinger over TUS (using `.hostinger/site.json`), images first and pages last. That covers pages, `sections/`, `index.html`, `newsletter.html`, `newsletter/`, manifest, css/js, `data/`, `images/city|maps|brand`, icons, `sitemap.xml` and `robots.txt`. If that upload fails, it falls back to a full static-archive redeploy of the public site.
3. Uploads new or changed files under the gitignored `images/stories/` and `images/og/`. `.hostinger/sync_state.py` tracks what has been uploaded in `.hostinger/uploaded-state.json`; delete that file to force a re-upload.
4. Clears the Hostinger cache (non-fatal if it fails).

Note: files pruned locally are not deleted from Hostinger.

Hostinger Git auto-deploy from this repository is not enabled yet: there is no active Git installation on the hosting account. To turn it on, connect GitHub once in hPanel under Websites → Manage → Advanced → Git. Direct Hostinger uploads from `deploy.sh` already work without that step.
