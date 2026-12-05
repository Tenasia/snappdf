<?php

declare(strict_types=1);

// Demo page: paste or upload HTML, get a PDF. HTML only, Chromium network off.
// Basic auth unless DEMO_AUTH=off; renders are limited per client and in total either way.

require __DIR__ . '/../vendor/autoload.php';

use Beganovich\Snappdf\Snappdf;

const MAX_HTML_BYTES = 5 * 1024 * 1024;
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

// Chromium fetches the document from this server over loopback (no credentials), by one-time token.
if (preg_match('#^/_doc/([a-f0-9]{32})$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) {
    $doc = sys_get_temp_dir() . "/snappdf-doc-{$m[1]}.html";
    if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || !is_file($doc)) {
        http_response_code(404);
        exit;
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
        header('WWW-Authenticate: Basic realm="snappdf demo"');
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
        // Default to no page margins; a later @page rule in the document still wins.
        $style = '<style>@page { margin: 0 }</style>';
        $source = preg_match('/<head\b[^>]*>/i', $source)
            ? preg_replace('/<head\b[^>]*>/i', '$0' . $style, $source, 1)
            : preg_replace('/^(\s*<!doctype[^>]*>)?/i', '$1' . $style, $source, 1);

        $token = bin2hex(random_bytes(16));
        $doc = sys_get_temp_dir() . "/snappdf-doc-{$token}.html";
        file_put_contents($doc, $source);
        $port = (int) $_SERVER['SERVER_PORT'];

        try {
            // Served over http (not file://) so the page cannot embed local files such as
            // /proc/self/environ. Every other request goes to a dead proxy, so the page cannot
            // reach the internet or other services on the host network.
            $pdf = (new Snappdf())
                ->setUrl("http://127.0.0.1:{$port}/_doc/{$token}")
                ->addChromiumArguments("--proxy-server=127.0.0.1:9 --proxy-bypass-list=<-loopback>;127.0.0.1:{$port}")
                ->waitBeforePrinting(2000)
                ->generate();
        } catch (Throwable $e) {
            error_log('snappdf demo: ' . $e->getMessage());
            $error = 'Rendering failed. Check the server log.';
        } finally {
            unlink($doc); // before any exit: exit() skips finally blocks
            fclose($slot);
        }

        if (!$error) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="snappdf-demo.pdf"');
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
    <title>snappdf demo</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 900px; margin: 2rem auto; padding: 0 1rem; color: #1f2937; }
        textarea { width: 100%; height: 40vh; font: 13px/1.4 ui-monospace, monospace; box-sizing: border-box; }
        button { margin-top: .75rem; padding: .6rem 1.2rem; font-size: 1rem; cursor: pointer; }
        .error { color: #b91c1c; }
        small { color: #6b7280; }
        button:disabled { opacity: .6; cursor: progress; }
        #status { margin-top: 1rem; padding: .75rem 1rem; border-radius: 8px; background: #f3f4f6; }
        #status[data-state="error"] { background: #fef2f2; color: #b91c1c; }
        #status[data-state="done"] { background: #ecfdf5; color: #065f46; }
        #status progress { width: 100%; height: .5rem; margin-top: .5rem; }
        .spinner { display: inline-block; width: 1em; height: 1em; margin-right: .5rem; vertical-align: -.15em;
            border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: spin .8s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner { animation-duration: 2.4s; } }
        #file-info { color: #065f46; }
    </style>
</head>
<body>
    <h1>snappdf demo</h1>
    <p>Paste or upload HTML and render it to PDF with headless Chromium. <small>HTML only, max 5 MB. External images, fonts and links are blocked, so inline them. Pages have no margins unless the HTML sets an <code>@page</code> rule. Up to <?= RATE_LIMIT ?> PDFs every <?= RATE_WINDOW / 60 ?> minutes.</small></p>
    <?php if ($error): ?><p class="error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif ?>
    <form method="post" enctype="multipart/form-data" target="_blank">
        <p><label for="file">Upload an .html file</label> <input id="file" name="file" type="file" accept=".html,.htm,text/html"> <small>(used instead of the text box)</small></p>
        <p id="file-info" hidden></p>
        <label for="html">Or paste HTML</label>
        <textarea id="html" name="html" spellcheck="false"><?= htmlspecialchars((string) $html) ?></textarea>
        <button type="submit">Render PDF</button>
        <div id="status" role="status" aria-live="polite" hidden></div>
    </form>
    <script>
    (() => {
        const form = document.querySelector('form');
        const fileInput = document.getElementById('file');
        const fileInfo = document.getElementById('file-info');
        const button = form.querySelector('button');
        const status = document.getElementById('status');
        const mb = (n) => (n / 1048576).toFixed(n < 104858 ? 2 : 1) + ' MB';
        let timer;

        const show = (state, html) => {
            status.hidden = false;
            status.dataset.state = state;
            status.innerHTML = html;
            status.scrollIntoView({ block: 'nearest' });
        };
        const esc = (t) => t.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

        fileInput.addEventListener('change', () => {
            const f = fileInput.files[0];
            fileInfo.hidden = !f;
            if (f) fileInfo.textContent = `✓ Selected ${f.name} (${mb(f.size)}). It will be used instead of the text box.`;
        });

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const f = fileInput.files[0];
            if (f && f.size > 5 * 1048576) return show('error', `${esc(f.name)} is ${mb(f.size)}. The limit is 5 MB.`);

            // Open the tab now, while we still have the click; browsers block pop-ups opened later.
            const tab = window.open('', '_blank');
            if (tab) tab.document.write('<title>Rendering PDF…</title><body style="font:16px system-ui;display:grid;place-items:center;height:90vh;margin:0;background:#111;color:#eee">Rendering your PDF…</body>');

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
                show('busy', '<span class="spinner" aria-hidden="true"></span>Uploaded ✓ Rendering PDF… <span id="secs">0s</span>');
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
                        + `<a href="${url}" target="_blank">Open PDF</a> · <a href="${url}" download="snappdf-demo.pdf">Download</a>`);
                    return;
                }

                if (tab) tab.close();
                const message = xhr.status === 0 ? 'Network error. Check your connection and try again.'
                    : xhr.status === 401 ? 'Your session expired. Reload the page and sign in again.'
                    : (await xhr.response?.text?.()) || `Rendering failed (HTTP ${xhr.status}).`;
                show('error', esc(message.slice(0, 300)));
            };
            xhr.send(new FormData(form));
        });
    })();
    </script>
</body>
</html>
