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

The script copies every `fox-valley-digest-YYYY-MM-DD[-vN].pdf` into `archive/`, sets the newest (highest date, then highest version — so a `-v2` beats the unversioned file for the same day) as `latest.pdf`, regenerates `manifest.json`, and refreshes `images/edition-cover.jpg` when `reports/preview/cover.png` exists.

## Comment form

Configured in `js/config.js`:

- `FORM_ENDPOINT` — FormSubmit AJAX URL
- `OWNER_EMAIL` — same inbox, used for the mailto fallback if the AJAX request fails

The first real submission causes FormSubmit to email a one-time activation link to that inbox. Confirm it before comments will be delivered. This site does not submit the form for you.

Open Graph, Twitter, and canonical URLs in `index.html` (and `SITE_URL` in `js/config.js`) are set to the live GitHub Pages address:

https://pr7928.github.io/fox-valley-daily-digest/

## Deploy command

After `publish.sh` has updated `latest.pdf`, `archive/`, `manifest.json`, and the edition cover, push those changes to GitHub Pages:

```bash
/workspace/fox-valley-site/publish.sh && /workspace/fox-valley-site/deploy.sh
```

`deploy.sh` commits only the files the daily publish step updates, then pushes to `main`. If nothing changed, it exits 0 and does nothing. It is safe to run unattended (no prompts, no force-push).
