<?php

declare(strict_types=1);

// Demo page: paste or upload HTML, get a PDF. HTML only, behind basic auth, Chromium network off.

require __DIR__ . '/../vendor/autoload.php';

use Beganovich\Snappdf\Snappdf;

const MAX_HTML_BYTES = 5 * 1024 * 1024;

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

$user = getenv('DEMO_USER') ?: '';
$pass = getenv('DEMO_PASSWORD') ?: '';

if ($user === '' || $pass === '') {
    http_response_code(503);
    exit('DEMO_USER and DEMO_PASSWORD must be set.');
}

$userOk = hash_equals($user, $_SERVER['PHP_AUTH_USER'] ?? '');
$passOk = hash_equals($pass, $_SERVER['PHP_AUTH_PW'] ?? '');

if (!$userOk || !$passOk) {
    header('WWW-Authenticate: Basic realm="snappdf demo"');
    http_response_code(401);
    exit('Authentication required.');
}

$error = null;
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
        }

        if (!$error) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="snappdf-demo.pdf"');
            echo $pdf;
            exit;
        }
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
        textarea { width: 100%; height: 60vh; font: 13px/1.4 ui-monospace, monospace; box-sizing: border-box; }
        button { margin-top: .75rem; padding: .6rem 1.2rem; font-size: 1rem; cursor: pointer; }
        .error { color: #b91c1c; }
        small { color: #6b7280; }
    </style>
</head>
<body>
    <h1>snappdf demo</h1>
    <p>Paste or upload HTML and render it to PDF with headless Chromium. <small>HTML only, max 5 MB. External images, fonts and links are blocked, so inline them. Pages have no margins unless the HTML sets an <code>@page</code> rule.</small></p>
    <?php if ($error): ?><p class="error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif ?>
    <form method="post" enctype="multipart/form-data" target="_blank">
        <p><label for="file">Upload an .html file</label> <input id="file" name="file" type="file" accept=".html,.htm,text/html"> <small>(used instead of the text box)</small></p>
        <label for="html">Or paste HTML</label>
        <textarea id="html" name="html" spellcheck="false"><?= htmlspecialchars((string) $html) ?></textarea>
        <button type="submit">Render PDF</button>
    </form>
</body>
</html>
