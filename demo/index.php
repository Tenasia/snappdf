<?php

declare(strict_types=1);

// Demo page: paste HTML, get a PDF. HTML only, behind basic auth, Chromium network off.

require __DIR__ . '/../vendor/autoload.php';

use Beganovich\Snappdf\Snappdf;

const MAX_HTML_BYTES = 64 * 1024; // data: URLs go through argv, which Linux caps at 128 KiB per argument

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($html) || trim($html) === '') {
        $error = 'Paste some HTML first.';
    } elseif (strlen($html) > MAX_HTML_BYTES) {
        $error = 'HTML is larger than 64 KB.';
    } else {
        try {
            // Load from a data: URL rather than a temp file so the page cannot embed file:// paths
            // (e.g. /proc/self/environ), and send every request to a dead proxy so it cannot reach
            // other services on the host network.
            $pdf = (new Snappdf())
                ->setUrl('data:text/html;base64,' . base64_encode($html))
                ->addChromiumArguments('--proxy-server=127.0.0.1:9 --proxy-bypass-list=<-loopback>')
                ->waitBeforePrinting(2000)
                ->generate();

            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="snappdf-demo.pdf"');
            echo $pdf;
            exit;
        } catch (Throwable $e) {
            error_log('snappdf demo: ' . $e->getMessage());
            $error = 'Rendering failed. Check the server log.';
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
    <p>Paste HTML and render it to PDF with headless Chromium. <small>HTML only (max 64 KB). External images, fonts and links are blocked.</small></p>
    <?php if ($error): ?><p class="error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif ?>
    <form method="post" target="_blank">
        <label for="html">HTML</label>
        <textarea id="html" name="html" spellcheck="false"><?= htmlspecialchars((string) $html) ?></textarea>
        <button type="submit">Render PDF</button>
    </form>
</body>
</html>
