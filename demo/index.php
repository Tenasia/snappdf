<?php

declare(strict_types=1);

// Misquillaci HTML to PDF Converter: paste or upload HTML, get a PDF. HTML only, Chromium network off.
// Basic auth unless DEMO_AUTH=off; renders are limited per client and in total either way.

require __DIR__ . '/../vendor/autoload.php';

use Beganovich\Snappdf\Snappdf;

const MAX_HTML_BYTES = 5 * 1024 * 1024;
const MAX_API_HTML_BYTES = 16 * 1024 * 1024; // reports inline their images as data: URIs (fcg is ~9 MB)
// Default PHP JSON escaping can triple non-ASCII text (\u00e9), so the request body may be up to 3x the HTML.
const MAX_API_BODY_BYTES = 3 * MAX_API_HTML_BYTES + 1024 * 1024;
const MAX_CONCURRENT_RENDERS = 2;
const RATE_LIMIT = 10;      // renders per client...
const RATE_WINDOW = 600;    // ...per this many seconds

// The client's IP: behind a proxy (private REMOTE_ADDR) take the rightmost public X-Forwarded-For
// entry, which the nearest trusted proxy added; leftmost entries can be forged by the client.
function client_ip(): string
{
    $public = fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    $remote = $_SERVER['REMOTE_ADDR'];
    if ($public($remote)) {
        return $remote;
    }
    foreach (array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) as $ip) {
        if ($public(trim($ip))) {
            return trim($ip);
        }
    }
    return $remote;
}

// Records one render for $ip. Returns 0 if allowed, otherwise the seconds until the next one is.
function rate_limit_wait(string $ip): int
{
    $dir = sys_get_temp_dir() . '/snappdf-rate';
    @mkdir($dir, 0700);
    $fh = fopen($dir . '/' . sha1($ip), 'c+');
    flock($fh, LOCK_EX);
    $now = time();
    $hits = array_values(array_filter(json_decode(stream_get_contents($fh) ?: '[]', true) ?: [], fn ($t) => $t > $now - RATE_WINDOW));
    $wait = count($hits) >= RATE_LIMIT ? $hits[0] + RATE_WINDOW - $now + 1 : 0;
    if (!$wait) {
        $hits[] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($hits));
    fclose($fh);
    return $wait;
}

// Takes one of MAX_CONCURRENT_RENDERS slots; the lock is released when the handle closes.
function take_render_slot()
{
    for ($i = 0; $i < MAX_CONCURRENT_RENDERS; $i++) {
        $fh = fopen(sys_get_temp_dir() . "/snappdf-slot-{$i}.lock", 'c');
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            return $fh;
        }
        fclose($fh);
    }
    return null;
}

// Renders $html to PDF bytes. $pageCss is injected at the top of <head>, so a later @page rule in the document still wins.
// Served over http (not file://) so the page cannot embed local files such as /proc/self/environ. Every
// other request goes to a dead proxy, so the page cannot reach the internet or other services on the host network.
function render_pdf(string $html, string $pageCss, bool $scripts = true): string
{
    // This variable replaces the library's whole argument list, which would drop the network block below.
    if (getenv('SNAPPDF_EXECUTABLE_ARGUMENTS')) {
        throw new RuntimeException('SNAPPDF_EXECUTABLE_ARGUMENTS is set; refusing to render without the network block.');
    }

    $style = "<style>{$pageCss}</style>";
    $html = preg_match('/<head\b[^>]*>/i', $html)
        ? preg_replace('/<head\b[^>]*>/i', '$0' . $style, $html, 1)
        : preg_replace('/^(\s*<!doctype[^>]*>)?/i', '$1' . $style, $html, 1);

    $token = bin2hex(random_bytes(16));
    // A .noscript document is served with a CSP that blocks all scripts: WebRTC (STUN/TURN over UDP)
    // ignores the proxy, so scripts are the one way a page could still reach the network.
    $doc = sys_get_temp_dir() . "/snappdf-doc-{$token}" . ($scripts ? '' : '.noscript') . '.html';
    file_put_contents($doc, $html);
    $port = (int) $_SERVER['SERVER_PORT'];

    try {
        return (new Snappdf())
            ->setUrl("http://127.0.0.1:{$port}/_doc/{$token}")
            ->addChromiumArguments("--proxy-server=127.0.0.1:9 --proxy-bypass-list=<-loopback>;127.0.0.1:{$port}")
            ->waitBeforePrinting(2000)
            ->generate();
    } finally {
        unlink($doc);
    }
}

// PDF_API_TOKENS="name:token,name:token" => [name => token]
function api_tokens(): array
{
    $tokens = [];
    foreach (explode(',', getenv('PDF_API_TOKENS') ?: '') as $pair) {
        [$name, $token] = array_pad(explode(':', trim($pair), 2), 2, '');
        if ($name !== '' && $token !== '') {
            $tokens[$name] = $token;
        }
    }
    return $tokens;
}

function api_reply(int $status, string $body, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    foreach ($headers as $h) {
        header($h);
    }
    exit($body);
}

// POST /api/pdf: JSON in, PDF out, bearer token per app (see README).
function handle_api(): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        api_reply(405, 'Method not allowed.', ['Allow: POST']);
    }

    $bearer = preg_match('/^Bearer (.+)$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m) ? $m[1] : '';
    $name = null;
    foreach (api_tokens() as $n => $token) { // no early exit: compare every entry
        if (hash_equals($token, $bearer)) {
            $name = $n;
        }
    }
    if ($name === null) {
        api_reply(401, 'Unauthorized.');
    }

    // PHP discards bodies over post_max_size, so check the declared length before reading.
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_API_BODY_BYTES) {
        api_reply(413, sprintf('Request body is larger than %d MB.', MAX_API_BODY_BYTES / 1024 / 1024));
    }

    // Answer 429 at once when both slots are busy: a waiting request would hold a PHP worker
    // that Chromium needs to fetch /_doc, stalling the renders in progress. Callers retry.
    if (!($slot = take_render_slot())) {
        api_reply(429, 'The PDF maker is busy. Try again shortly.', ['Retry-After: 2']);
    }

    $raw = stream_get_contents(fopen('php://input', 'r'), MAX_API_BODY_BYTES);
    $body = json_decode($raw === false ? '' : $raw, true);
    $html = is_array($body) ? ($body['html'] ?? null) : null;
    if (!is_string($html) || trim($html) === '') {
        api_reply(400, 'Send JSON with a non-empty "html" string.');
    }
    if (strlen($html) > MAX_API_HTML_BYTES) {
        api_reply(413, sprintf('HTML is larger than %d MB.', MAX_API_HTML_BYTES / 1024 / 1024));
    }

    $paper = strtolower((string) ($body['paper'] ?? 'A4'));
    $landscape = ($body['landscape'] ?? false) === true;
    if (!in_array($paper, ['a4', 'letter'], true) || !is_bool($body['landscape'] ?? false)) {
        api_reply(400, 'Invalid "paper" (A4 or Letter) or "landscape" (boolean).');
    }
    $filename = substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string) ($body['filename'] ?? '')), 0, 100) ?: 'document.pdf';

    $start = microtime(true);
    try {
        // Reports need no JavaScript (dompdf never ran it), so API documents get the no-script policy.
        $pdf = render_pdf($html, '@page { size: ' . ($paper === 'a4' ? 'A4' : 'Letter') . ($landscape ? ' landscape' : ' portrait') . '; margin: 0 }', false);
    } catch (Throwable $e) {
        error_log("pdf api: {$name} failed: " . $e->getMessage());
        api_reply(500, 'Conversion failed.');
    } finally {
        fclose($slot);
    }

    error_log(sprintf('pdf api: %s %dB %dms', $name, strlen($pdf), (microtime(true) - $start) * 1000));
    header('Content-Type: application/pdf');
    header("Content-Disposition: attachment; filename=\"{$filename}\"");
    echo $pdf;
    exit;
}

// Chromium fetches the document from this server over loopback (no credentials), by one-time token.
if (preg_match('#^/_doc/([a-f0-9]{32})$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) {
    $doc = sys_get_temp_dir() . "/snappdf-doc-{$m[1]}.html";
    $noscript = sys_get_temp_dir() . "/snappdf-doc-{$m[1]}.noscript.html";
    if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || (!is_file($doc) && !is_file($noscript))) {
        http_response_code(404);
        exit;
    }
    if (is_file($noscript)) {
        $doc = $noscript;
        header("Content-Security-Policy: script-src 'none'");
    }
    header('Content-Type: text/html; charset=utf-8');
    readfile($doc);
    exit;
}

// Anything else from loopback is the page being rendered (users come in through the proxy).
// Answer 404 instead of a 401 login challenge, which would leave headless Chromium waiting forever.
if ($_SERVER['REMOTE_ADDR'] === '127.0.0.1') {
    http_response_code(404);
    exit;
}

// The API has its own bearer-token auth, so it must not get the basic-auth challenge below.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/api/pdf') {
    handle_api();
}

if (strtolower(getenv('DEMO_AUTH') ?: 'on') !== 'off') {
    $user = getenv('DEMO_USER') ?: '';
    $pass = getenv('DEMO_PASSWORD') ?: '';

    if ($user === '' || $pass === '') {
        http_response_code(503);
        exit('DEMO_USER and DEMO_PASSWORD must be set, or DEMO_AUTH=off.');
    }

    $userOk = hash_equals($user, $_SERVER['PHP_AUTH_USER'] ?? '');
    $passOk = hash_equals($pass, $_SERVER['PHP_AUTH_PW'] ?? '');

    if (!$userOk || !$passOk) {
        header('WWW-Authenticate: Basic realm="Misquillaci HTML to PDF Converter"');
        http_response_code(401);
        exit('Authentication required.');
    }
}

$error = null;
$status = 422;
$html = $_POST['html'] ?? file_get_contents(__DIR__ . '/sample.html');
$upload = $_FILES['file'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $source = $html;

    if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
        $source = $upload['error'] === UPLOAD_ERR_OK ? file_get_contents($upload['tmp_name']) : null;
    }

    if (empty($_POST) && empty($_FILES)) {
        $error = 'The upload is larger than 5 MB.'; // PHP drops the whole body when post_max_size is exceeded
    } elseif ($source === null || $source === false) {
        $error = 'The upload failed or is larger than 5 MB.';
    } elseif (!is_string($source) || trim($source) === '') {
        $error = 'Paste or upload some HTML first.';
    } elseif (strlen($source) > MAX_HTML_BYTES) {
        $error = 'HTML is larger than 5 MB.';
    } elseif ($wait = rate_limit_wait(client_ip())) {
        $status = 429;
        header("Retry-After: {$wait}");
        $error = sprintf('You can make %d PDFs every %d minutes. Try again in %d minute(s).', RATE_LIMIT, RATE_WINDOW / 60, (int) ceil($wait / 60));
    } elseif (!($slot = take_render_slot())) {
        $status = 429;
        header('Retry-After: 10');
        $error = 'The PDF maker is busy right now. Try again in a few seconds.';
    } else {
        try {
            // Default to no page margins; a later @page rule in the document still wins.
            $pdf = render_pdf($source, '@page { margin: 0 }');
        } catch (Throwable $e) {
            error_log('snappdf demo: ' . $e->getMessage());
            $error = 'Conversion failed. Please try again.';
        } finally {
            fclose($slot);
        }

        if (!$error) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="document.pdf"');
            echo $pdf;
            exit;
        }
    }

    if ($error) {
        http_response_code($status);
    }

    if ($error && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'snappdf-demo') {
        header('Content-Type: text/plain; charset=utf-8');
        exit($error);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Misquillaci HTML to PDF Converter</title>
    <style>
        :root { --ink: #0f172a; --muted: #64748b; --line: #e2e8f0; --brand: #1d4ed8; --brand-2: #2563eb; --bg: #f1f5f9; }
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }
        body { margin: 0; min-height: 100vh; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink);
            background: radial-gradient(1200px 500px at 50% -200px, #dbeafe, transparent), var(--bg); }
        main { max-width: 760px; margin: 0 auto; padding: 3rem 1.25rem 4rem; }
        header { display: flex; align-items: center; gap: .9rem; margin-bottom: 1.75rem; }
        .logo { flex: none; width: 44px; height: 44px; border-radius: 12px; display: grid; place-items: center; color: #fff;
            background: linear-gradient(135deg, var(--brand), #7c3aed); box-shadow: 0 6px 16px rgb(29 78 216 / .25); }
        h1 { margin: 0; font-size: 1.5rem; letter-spacing: -.02em; }
        header p { margin: .1rem 0 0; color: var(--muted); }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 1.5rem; box-shadow: 0 1px 2px rgb(15 23 42 / .04), 0 12px 32px rgb(15 23 42 / .06); }
        .drop { display: flex; flex-direction: column; align-items: center; gap: .35rem; padding: 2.25rem 1rem; text-align: center; cursor: pointer;
            border: 2px dashed #cbd5e1; border-radius: 12px; background: #f8fafc; transition: border-color .15s, background .15s; }
        .drop:hover, .drop.over { border-color: var(--brand-2); background: #eff6ff; }
        .drop:focus-within { outline: 3px solid rgb(37 99 235 / .35); outline-offset: 2px; }
        .drop svg { color: var(--brand-2); }
        .drop strong { font-size: 1.05rem; }
        .drop span { color: var(--muted); font-size: .9rem; }
        .drop input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        .file { display: flex; align-items: center; gap: .75rem; margin-top: 1rem; padding: .75rem 1rem; border: 1px solid #bbf7d0; border-radius: 10px; background: #f0fdf4; color: #166534; }
        .file b { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .link { border: 0; background: none; padding: 0; color: inherit; font: inherit; text-decoration: underline; cursor: pointer; }
        details { margin-top: 1.25rem; border-top: 1px solid var(--line); padding-top: 1rem; }
        summary { cursor: pointer; font-weight: 600; color: #334155; }
        details p { margin: .5rem 0; color: var(--muted); font-size: .9rem; }
        textarea { width: 100%; height: 34vh; min-height: 200px; padding: .85rem; border: 1px solid var(--line); border-radius: 10px; resize: vertical;
            font: 12.5px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; color: #1e293b; background: #f8fafc; }
        textarea:focus { outline: 3px solid rgb(37 99 235 / .25); border-color: var(--brand-2); }
        .actions { display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; margin-top: 1.5rem; }
        .actions small { color: var(--muted); }
        button[type=submit] { display: inline-flex; align-items: center; gap: .5rem; padding: .75rem 1.4rem; border: 0; border-radius: 10px; cursor: pointer;
            font: 600 1rem system-ui, sans-serif; color: #fff; background: linear-gradient(135deg, var(--brand-2), var(--brand)); box-shadow: 0 6px 16px rgb(29 78 216 / .3); }
        button[type=submit]:hover { filter: brightness(1.08); }
        button[type=submit]:focus-visible { outline: 3px solid rgb(37 99 235 / .4); outline-offset: 2px; }
        button:disabled { opacity: .6; cursor: progress; }
        .error, #status[data-state="error"] { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
        .error { padding: .75rem 1rem; border: 1px solid; border-radius: 10px; }
        #status { margin-top: 1.25rem; padding: .85rem 1rem; border: 1px solid var(--line); border-radius: 10px; background: #f8fafc; }
        #status[data-state="done"] { background: #f0fdf4; color: #166534; border-color: #bbf7d0; }
        #status a { color: inherit; font-weight: 600; }
        #status progress { display: block; width: 100%; height: .4rem; margin-top: .6rem; accent-color: var(--brand-2); }
        .spinner { display: inline-block; width: 1em; height: 1em; margin-right: .5rem; vertical-align: -.15em;
            border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: spin .8s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner { animation-duration: 2.4s; } .drop { transition: none; } }
        .tips { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: .75rem; margin: 1.25rem 0 0; padding: 0; list-style: none; color: var(--muted); font-size: .875rem; }
        .tips li { padding: .75rem 1rem; border: 1px solid var(--line); border-radius: 12px; background: rgb(255 255 255 / .6); }
        .tips b { display: block; color: #334155; }
        footer { margin-top: 2rem; text-align: center; color: #94a3b8; font-size: .8rem; }
    </style>
</head>
<body>
<main>
    <header>
        <div class="logo" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 15l2 2 4-4"/></svg>
        </div>
        <div>
            <h1>Misquillaci HTML to PDF Converter</h1>
            <p>Turn an HTML file into a clean, print-ready PDF in seconds.</p>
        </div>
    </header>

    <form class="card" method="post" enctype="multipart/form-data" target="_blank">
        <?php if ($error): ?><p class="error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif ?>
        <label class="drop" id="drop">
            <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5"/><path d="M12 3v12"/></svg>
            <strong>Drop an HTML file here, or click to choose</strong>
            <span>.html or .htm, up to 5 MB</span>
            <input id="file" name="file" type="file" accept=".html,.htm,text/html">
        </label>
        <div class="file" id="file-info" hidden>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
            <b id="file-name"></b><button type="button" class="link" id="file-clear">Remove</button>
        </div>

        <details id="paste">
            <summary>Or paste HTML code</summary>
            <p>Used only when no file is chosen.</p>
            <label for="html" hidden>HTML code</label>
            <textarea id="html" name="html" spellcheck="false"><?= htmlspecialchars((string) $html) ?></textarea>
        </details>

        <div class="actions">
            <small>Up to <?= RATE_LIMIT ?> PDFs every <?= RATE_WINDOW / 60 ?> minutes.</small>
            <button type="submit">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M5 21h14"/></svg>
                Convert to PDF
            </button>
        </div>
        <div id="status" role="status" aria-live="polite" hidden></div>
    </form>

    <ul class="tips">
        <li><b>Self-contained files work best</b>Images and fonts must be built into the file. Links to outside images or fonts are blocked for safety.</li>
        <li><b>Margins</b>Pages print edge to edge unless the HTML sets its own page margins (<code>@page</code>).</li>
        <li><b>Private</b>Files are deleted right after the PDF is made. Nothing is stored.</li>
    </ul>
    <footer>Misquillaci · HTML to PDF Converter</footer>
</main>
<script>
(() => {
    const form = document.querySelector('form');
    const fileInput = document.getElementById('file');
    const fileInfo = document.getElementById('file-info');
    const drop = document.getElementById('drop');
    const button = form.querySelector('button[type=submit]');
    const status = document.getElementById('status');
    const mb = (n) => n < 1048576 ? Math.max(1, Math.round(n / 1024)) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
    const esc = (t) => t.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    let timer;

    const show = (state, html) => {
        status.hidden = false;
        status.dataset.state = state;
        status.innerHTML = html;
        status.scrollIntoView({ block: 'nearest' });
    };

    const updateFile = () => {
        const f = fileInput.files[0];
        fileInfo.hidden = !f;
        drop.hidden = !!f;
        if (f) document.getElementById('file-name').textContent = `${f.name} (${mb(f.size)})`;
    };
    fileInput.addEventListener('change', updateFile);
    document.getElementById('file-clear').addEventListener('click', () => { fileInput.value = ''; updateFile(); });

    ['dragenter', 'dragover'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.add('over'); }));
    ['dragleave', 'drop'].forEach((t) => drop.addEventListener(t, () => drop.classList.remove('over')));
    drop.addEventListener('drop', (e) => {
        e.preventDefault();
        if (!e.dataTransfer.files.length) return;
        fileInput.files = e.dataTransfer.files;
        updateFile();
    });

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const f = fileInput.files[0];
        const paste = document.getElementById('paste');
        if (!f && !paste.open) { paste.open = true; return show('error', 'Choose a file first, or paste HTML code below (a sample is filled in).'); }
        if (f && f.size > 5 * 1048576) return show('error', `${esc(f.name)} is ${mb(f.size)}. The limit is 5 MB.`);
        const pdfName = (f ? f.name.replace(/\.html?$/i, '') : 'document') + '.pdf';

        // Open the tab now, while we still have the click; browsers block pop-ups opened later.
        const tab = window.open('', '_blank');
        if (tab) tab.document.write('<title>Converting…</title><body style="font:16px system-ui;display:grid;place-items:center;height:90vh;margin:0;background:#0f172a;color:#e2e8f0">Converting your file to PDF…</body>');

        const started = performance.now();
        const xhr = new XMLHttpRequest();
        xhr.open('POST', location.href);
        xhr.setRequestHeader('X-Requested-With', 'snappdf-demo');
        xhr.responseType = 'blob';
        button.disabled = true;
        show('busy', '<span class="spinner" aria-hidden="true"></span>Uploading… <span id="pct">0%</span><progress max="100" value="0"></progress>');

        xhr.upload.onprogress = (e) => {
            if (!e.lengthComputable) return;
            const pct = Math.round((e.loaded / e.total) * 100);
            status.querySelector('progress')?.setAttribute('value', pct);
            const label = document.getElementById('pct');
            if (label) label.textContent = `${pct}% of ${mb(e.total)}`;
        };
        xhr.upload.onload = () => {
            show('busy', '<span class="spinner" aria-hidden="true"></span>Uploaded ✓ Converting to PDF… <span id="secs">0s</span>');
            timer = setInterval(() => {
                const secs = document.getElementById('secs');
                if (secs) secs.textContent = Math.round((performance.now() - started) / 1000) + 's';
            }, 500);
        };
        xhr.onloadend = async () => {
            clearInterval(timer);
            button.disabled = false;
            const secs = ((performance.now() - started) / 1000).toFixed(1);

            if (xhr.status === 200 && xhr.response?.type === 'application/pdf') {
                const url = URL.createObjectURL(xhr.response);
                if (tab && !tab.closed) tab.location = url;
                show('done', `✓ PDF ready (${mb(xhr.response.size)}, ${secs}s)${tab ? ', opened in a new tab' : ''}. `
                    + `<a href="${url}" target="_blank">Open PDF</a> · <a href="${url}" download="${esc(pdfName)}">Download</a>`);
                return;
            }

            if (tab) tab.close();
            const message = xhr.status === 0 ? 'Network error. Check your connection and try again.'
                : xhr.status === 401 ? 'Your session expired. Reload the page and sign in again.'
                : (await xhr.response?.text?.()) || `Conversion failed (HTTP ${xhr.status}).`;
            show('error', esc(message.slice(0, 300)));
        };
        xhr.send(new FormData(form));
    });
})();
</script>
</body>
</html>
