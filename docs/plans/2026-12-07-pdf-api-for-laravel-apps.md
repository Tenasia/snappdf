# Plan: PDF API on pdf.misquillaci.com for the 5 assessment apps

**Status (2026-12-07):** Approved by John (Option A: central service). Not started.
**Written for:** Claude Sonnet (Claude Code subagent). Any `AGENTS.md` in a repo you touch overrides this plan.
**Owner:** John Alvic approves every merge, every deploy and every production change.
**Requested by:** Jr Peralta: "from dompdf to headless chromium".

## Goal

The 5 Laravel apps make their assessment PDFs with dompdf. Switch them to headless Chromium by calling one shared PDF API on `pdf.misquillaci.com`. That service already exists: it's this repo's `demo/` server, a form only. Done means:

1. `POST https://pdf.misquillaci.com/api/pdf` takes HTML plus a per-app token and returns PDF bytes. The existing web form keeps working unchanged.
2. Each app renders every PDF through one `PdfRenderer` class. An env switch `PDF_DRIVER=chromium|dompdf` picks the engine, and dompdf is the automatic fallback when the API fails.
3. Every PDF template renders correctly in Chromium (checked side by side on staging), and the `dev` → staging → `main` → prod path is followed in each repo.

## What exists today (checked 2026-12-07)

### The PDF service (this repo, `Tenasia/snappdf`)
- `demo/index.php` (384 lines) is a single PHP file run by `php -S` (`demo/Dockerfile`, PHP 8.4 + Debian `chromium`).
- What it does now: basic auth (`DEMO_AUTH`, `DEMO_USER`, `DEMO_PASSWORD`), 5 MB HTML limit, 10 renders per IP per 10 minutes, 2 concurrent renders (file locks).
- Rendering: the HTML is written to a temp file and served to Chromium over loopback at `/_doc/<token>`. Every rendered document gets `Content-Security-Policy: script-src 'none'`, because WebRTC can send UDP past the proxy, and the `snappdf` Docker network is `internal` (no outbound route). **All other network access from Chromium is blocked** by a dead proxy (`--proxy-server=127.0.0.1:9`). **Keep this.** It is what stops a rendered page from reaching other services on the VPS. As a result, every image and font must be inside the HTML as a `data:` URI.
- It injects `@page { margin: 0 }` at the top of `<head>`, so a template's own `@page` rule still wins.
- Production: the Misquillaci CRM VPS (2 cores, shared with the CRM). `/opt/snappdf/compose.yml` sets the container to 1 CPU, 768 MB and 512 pids. Env lives in `/opt/snappdf/.env`. Caddy proxies `pdf.misquillaci.com` to `snappdf-demo:8080`.
- **A push to `master` is live within 5 minutes** (cron runs `/opt/snappdf/deploy.sh`). Never push unreviewed work to `master`.
- Tests: `tests/SnappdfTest.php` (PHPUnit) covers the library only. The demo server has no tests.

### The 5 apps (`jrperalta2802/{emav1,xrayv2,wdi,pps,fcg}`)
- All 5: Laravel 12, PHP 8.2+/8.3, Inertia React, `barryvdh/laravel-dompdf` ^3.1. Branches: `main` = prod, `dev` = staging.
- Deploy: GitHub Actions (`.github/workflows/deploy-dev.yml`, `deploy-production.yml`) SSH into the apps' VPS (187.77.121.82, PHP-FPM, no Docker; e.g. `/var/www/production/ema`), run `composer install`, `npm run build` and `artisan config:cache`.
- Each app already has dev-only routes that show a report as HTML (`/dev/pdf/.../html/{id}`) and as a PDF. Use them for the side-by-side check.

| Repo | dompdf call sites | Templates |
|---|---|---|
| emav1 | `AssessmentController` ~L188 (`output()`, then POST to Apps Script + mail attach); `StoreExportController` L34 & L57 (`download`); `routes/web.php` dev route | `pdf/assessment`, `pdf/assessment-v2` (+ `pdf/partials`) |
| xrayv2 | `AssessmentController` ~L287; `StoreExportController` L23; dev route | `pdf/xray-assessment`, `pdf/xray-assessment-v1` |
| wdi | `PdfExportController` L29 (`download`), L51 (`stream`), L79 (`output()` → Apps Script); `AssessmentController` ~L336; `StoreExportController` L34; dev route | `pdf/worldview-assessment` |
| pps | `AssessmentController` ~L295; `StoreExportController` L24; dev route if any | `pdf/assessment_result` |
| fcg | `StoreExportController` L22; dev route in `routes/web.php` | `pdf/assessment` (1,900 lines) |

Re-run `grep -rn "Pdf::\|PDF::\|loadView" app routes` in each repo before starting; this table may be out of date.

Templates load assets with **local file paths**, which Chromium can't use here:
- `<img src="{{ public_path('images/xray-logo.png') }}">`
- `@font-face { src: url('{{ public_path('fonts/poppins.regular.ttf') }}') }`

Some images are already `data:` URIs (`$logoData`, `$gradientBgData`, SVG charts); those work as they are.

## Decisions (made by John, 2026-12-07)

- **D1:** One central service on `pdf.misquillaci.com`; apps call it over HTTPS. No Chromium on the apps' VPS.
- **D2:** Build the API inside the existing `demo/index.php` server. No new service and no framework.
- **D3 (this plan's default; John can change it):** staging and prod of every app call the same service with **different tokens** (`ema-dev`, `ema-prod`, ...). Any token can be revoked by removing it from `/opt/snappdf/.env`.
- **D4 (default):** if the API fails (timeout, 5xx, a 429 still failing after one retry), the app logs a warning and renders with dompdf, so a participant never sees an error. dompdf stays installed until John decides to remove it (a later, separate PR).

## Task 1: API endpoint on the PDF service (repo `Tenasia/snappdf`)

Branch `feat/pdf-api` from `master`. Change `demo/index.php` (plus tests and the README section).

Contract:
```
POST /api/pdf
Authorization: Bearer <token>
Content-Type: application/json
{ "html": "<!doctype html>...", "paper": "A4" | "Letter" (default "A4"),
  "landscape": false, "filename": "report.pdf" (optional, used in Content-Disposition) }

200  application/pdf  (bytes)
400  invalid JSON / missing html / bad paper value      text/plain error
401  missing or unknown token                           (no WWW-Authenticate header)
413  html larger than 16 MB, or request body larger than 20 MB
429  busy; Retry-After header
500  conversion failed (details only in error_log, never in the response)
```

Steps:
1. **Route before basic auth.** Handle `/api/pdf` right after the loopback checks and before the `DEMO_AUTH` block, so API callers never get a basic-auth challenge. Any other method on `/api/pdf` → 405.
2. **Tokens:** env `PDF_API_TOKENS="ema-dev:<token>,ema-prod:<token>,..."`. Parse it into name → token and compare every entry with `hash_equals`. If the env is empty or missing, the API answers 401 to everything. Log the token **name** (never the token) with each render: `error_log("pdf api: {$name} {$bytes}B {$ms}ms")`.
3. **Limits:** 16 MB HTML (fcg's report is about 9 MB with inlined images) and a 20 MB request body; callers send compact JSON (`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`) and Caddy enforces the body limit before PHP buffers it. The web form keeps 5 MB. Don't apply the per-IP rate limit to valid tokens (all 5 apps share one IP). Apply the same `MAX_CONCURRENT_RENDERS` slots and answer 429 with `Retry-After: 2` **at once** when both are busy (Codex review: a waiting request holds a PHP worker that Chromium needs to fetch `/_doc`). The Laravel client retries, then falls back to dompdf.
4. **Rendering:** reuse the existing render path (temp doc served over `/_doc/<token>`, dead proxy, cleanup in `finally`). Move it into a function such as `render_pdf(string $html, string $pageCss): string` that both the form and the API call, so there's one copy. Default CSS for the API: `@page { size: A4 portrait; margin: 0 }` (or `Letter` / `landscape` from the request), injected the way the form injects its CSS, so a template's own `@page` still wins. Chromium's default paper is Letter; dompdf calls here used `setPaper('a4')`, so A4 is the right default.
5. **Filename:** keep only `[A-Za-z0-9._-]`, max 100 chars, default `document.pdf`.
6. **Tests:** add `tests/ApiTest.php`, or a shell script `demo/test-api.sh` run against `docker run` of the image if PHPUnit can't drive the `php -S` script easily. Cover: no token → 401; wrong token → 401; empty html → 400; >16 MB → 413; valid → 200 with body starting `%PDF-`; `paper=Letter` works; the form at `/` still asks for basic auth when `DEMO_AUTH` is on; a page with `<img src="https://example.com/x.png">` still renders (blocked request, no hang).
7. **Docs:** add an "HTTP API" section to `README.md` and `PDF_API_TOKENS=` to the env example, if there is one.
8. Run locally: `docker build -f demo/Dockerfile -t snappdf-demo . && docker run --rm -p 8080:8080 -e DEMO_AUTH=off -e PDF_API_TOKENS=test:abc snappdf-demo`, then `curl -sS -X POST localhost:8080/api/pdf -H 'Authorization: Bearer abc' -H 'Content-Type: application/json' -d '{"html":"<h1>Hi</h1>"}' -o /tmp/t.pdf`.
9. Open a PR to `master`. **Stop and ask John to review it.** Merging deploys within 5 minutes.

### Task 1b: production config (John's yes required for each step)
1. Generate 10 tokens (`openssl rand -hex 32`): `{ema,xray,wdi,pps,fcg}-{dev,prod}`. Never put them in git, a PR, a commit message or chat logs.
2. Show John the exact command that adds `PDF_API_TOKENS=...` to `/opt/snappdf/.env`. After his yes, run it, then `cd /opt/snappdf && docker compose up -d` so the container reloads the env.
3. Check from the apps' VPS: `curl -sS -o /dev/null -w '%{http_code}\n' -X POST https://pdf.misquillaci.com/api/pdf -H 'Authorization: Bearer <ema-dev token>' -H 'Content-Type: application/json' -d '{"html":"<p>ok</p>"}'` → `200`. Also check that the form still answers 401 without a login.

## Task 2: shared Laravel client (write once, copy into each app)

The same 2 files go into all 5 apps. Write and test them in **wdi** first (Task 3), then copy them unchanged.

**`config/services.php`**, new key:
```php
'pdf' => [
    'driver' => env('PDF_DRIVER', 'dompdf'),            // chromium | dompdf
    'url' => env('PDF_SERVICE_URL', 'https://pdf.misquillaci.com/api/pdf'),
    'token' => env('PDF_SERVICE_TOKEN'),
    'timeout' => (int) env('PDF_SERVICE_TIMEOUT', 30),
],
```
The default stays `dompdf`, so deploying the code changes nothing until the env says `chromium`.

**`app/Services/PdfRenderer.php`**, one public API used everywhere:
```php
public function render(string $view, array $data, string $paper = 'A4', bool $landscape = false): string // PDF bytes
public function download(string $view, array $data, string $filename, ...): \Illuminate\Http\Response  // attachment
public function stream(string $view, array $data, string $filename, ...): \Illuminate\Http\Response    // inline
```
Behaviour of `render()`:
1. `driver === 'dompdf'` → `Pdf::loadView($view, $data)->setPaper(strtolower($paper), $landscape ? 'landscape' : 'portrait')->output()`, the same as today.
2. `driver === 'chromium'`:
   - `$html = view($view, $data)->render();`
   - `$html = $this->inlineLocalAssets($html);` (below)
   - `Http::withToken(token)->timeout(timeout)->retry(2, 2000, fn ($e) => $e instanceof ConnectionException || ($e->response?->status() === 429), throw: false)->withBody(json_encode(['html' => $html, 'paper' => $paper, 'landscape' => $landscape], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'application/json')->post(url)` (compact JSON keeps the body under the service's 20 MB limit)
   - Success means status 200 and a body that starts with `%PDF-`. Return the body.
   - Anything else → `Log::warning('pdf service failed, falling back to dompdf', ['status' => ..., 'view' => $view])` (never log the token or the HTML), then return the dompdf output (D4).
3. **`inlineLocalAssets(string $html)`**: for every `src="..."`, `src='...'`, `url('...')` and `url("...")` whose value is an absolute path under `public_path()` or `storage_path()`, replace it with `data:<mime>;base64,...`. Use `realpath()` and check that the result still starts with `public_path()` or `storage_path()` (no `..` escapes). Mime comes from the extension (`png`, `jpg`/`jpeg`, `gif`, `svg` → `image/svg+xml`, `webp`, `ttf` → `font/ttf`, `otf` → `font/otf`, `woff`, `woff2`). Leave any other value untouched: `data:`, `http(s):` (that one won't load; log it once at debug level). Templates then need no edits for assets.
4. If `token` is empty while the driver is `chromium`: log an error and use dompdf.

**Tests** (`tests/Unit/PdfRendererTest.php` with `Http::fake()`):
- chromium + 200 `%PDF-` → returns those bytes, and the request carries the bearer token and A4.
- chromium + 500 / timeout / non-PDF body → falls back (assert the result starts with `%PDF-` from dompdf, and a warning is logged).
- 429 then 200 → retried and succeeds.
- `inlineLocalAssets`: a public png becomes `data:image/png;base64,...`, a ttf inside `url('...')` becomes `font/ttf`, `../../etc/passwd` and paths outside public/storage are untouched, and `data:` / `https:` stay as they are.
- `driver=dompdf` → no HTTP request (`Http::assertNothingSent()`).

## Task 3: wdi (pilot)

Branch `feat/chromium-pdf` from `main` in `jrperalta2802/wdi`.
1. Add the 2 files from Task 2 and the tests.
2. Replace every dompdf call site from the table with `PdfRenderer` (inject it through the controller method or the constructor):
   - `->download($fileName)` → `$pdfRenderer->download('pdf.worldview-assessment', [...], $fileName)`
   - `->stream($fileName)` → `->stream(...)`
   - `->output()` → `->render(...)`
   - Remove the `setPaper('a4', 'portrait')` calls (A4 portrait is the default). Keep every Apps Script / mail / storage step after the PDF exactly as it is.
   - Also the dev route in `routes/web.php`.
3. `.env.example`: add `PDF_DRIVER=dompdf`, `PDF_SERVICE_URL=https://pdf.misquillaci.com/api/pdf`, `PDF_SERVICE_TOKEN=`, each with a one-line comment.
4. `php artisan test` must pass. Also check `composer install --no-dev` + `php artisan config:cache` locally (no new packages are needed; `Http` is built in).
5. **Template check in Chromium:** use a local copy with seeded/fake data only, never production data. Render `/dev/pdf/assessment/html/{id}`, then render with `PDF_DRIVER=dompdf` and with `PDF_DRIVER=chromium` (the local driver can point at a local `docker run` of the service with a test token). Compare page by page and fix the template CSS where Chromium differs. Typical fixes: `page-break-*` → `break-before/after/inside`; elements that were absolutely positioned per page for dompdf; a missing `@page` size; tables that split badly (`break-inside: avoid` on rows/cards). Keep the visual design the same. This is an engine switch, not a redesign. Save before/after PNGs of every page in the PR description.
6. Merge `feat/chromium-pdf` → `dev` (staging deploys). **Ask John** to set on the wdi **staging** server `.env`: `PDF_DRIVER=chromium`, `PDF_SERVICE_TOKEN=<wdi-dev token>`, then `php artisan config:cache`. Show him the exact commands first; he says yes, then you run them.
7. On staging, John/Jr download real-looking reports through each route (download, stream, Drive upload). Check `storage/logs/laravel.log` for "falling back to dompdf" (there should be none).
8. Open the PR `feat/chromium-pdf` → `main`. Description: executive summary, call sites changed, before/after screenshots, rollback (`PDF_DRIVER=dompdf` + `config:cache`). No AI attribution lines. **Jr/John review and merge.**
9. After the merge: same env change on the **production** server with the `wdi-prod` token, after John's yes. Then download one prod report and check the log.

## Task 4: the other 4 apps

One repo at a time, in this order: **pps → xrayv2 → emav1 → fcg** (fcg last: biggest template). For each, repeat Task 3 steps 1–9 with that repo's call sites and templates. Copy `PdfRenderer.php` and its test unchanged from wdi. If a repo needs a change, make it in wdi too, so the 5 copies stay identical.

Repo-specific notes:
- **emav1:** `StoreExportController` L57 picks `$view` at run time (v1 vs v2), so pass the same variable. `AssessmentController` sends the PDF to Apps Script and attaches a stored file in `AssessmentResultMail`. Keep both and only swap how the bytes are made. Check both `assessment` and `assessment-v2`.
- **xrayv2:** two templates picked by `$response->version`. Check both.
- **pps / xrayv2:** some sites use an injected `$pdf->loadView(...)` (the facade instance) instead of `Pdf::loadView`. Replace those too.
- **fcg:** has `tests/Feature/PdfRouteSecurityTest.php`. It must still pass. Don't weaken the route protection it tests.

## Rollback

- Per app: `PDF_DRIVER=dompdf` in that server's `.env` + `php artisan config:cache`. Instant, no deploy.
- Service: revert the snappdf merge commit on `master` (live in 5 minutes). The apps then fall back to dompdf on their own (D4).

## Rules for this work

- Never put tokens, `.env` contents or participant data in git, PRs, logs or screenshots. Use fake data for the visual checks.
- Production servers (both VPSs): reading is fine. Before any write (env edits, restarts, deploys), show John the exact command and wait for his yes; one yes covers one change.
- Feature branch per repo → merge to `dev` for staging → PR to `main`. No force-pushes, no `git add .`, no direct commits to `main`/`master`.
- Never remove the dead-proxy network block, the `/_doc` loopback-only check, the no-script policy on API documents or the size caps in the service.
- Out of scope (ask John first): removing `barryvdh/laravel-dompdf`, redesigning templates, async/queued PDF jobs, URL-to-PDF in the API.

## Done checklist

- [ ] Task 1 merged; API answers 200 from the apps' VPS; form unchanged (401 without login)
- [ ] Task 1b tokens set (10)
- [ ] wdi: staging checked, PR merged, prod switched
- [ ] pps / xrayv2 / emav1 / fcg: same
- [ ] No "falling back to dompdf" warnings in any prod log after 3 days
- [ ] Report to John: per app, templates checked, before/after images, any CSS changed
