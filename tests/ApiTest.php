<?php

namespace Test\Snappdf;

use Beganovich\Snappdf\Snappdf;
use PHPUnit\Framework\TestCase;

// Drives demo/index.php through a real `php -S` server. Render tests need Chromium (SNAPPDF_EXECUTABLE_PATH or a downloaded build).
class ApiTest extends TestCase
{
    private static $server;
    private static int $port;
    private static string $host;
    private static ?string $chromium = null;

    public static function setUpBeforeClass(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return; // the multi-worker php -S fixture is not supported on Windows
        }
        try {
            self::$chromium = (new Snappdf())->getChromiumPath();
        } catch (\Throwable $e) {
        }
        // The server answers 404 to loopback callers (that is Chromium), so tests must connect from a non-loopback address.
        $udp = @stream_socket_client('udp://192.0.2.1:9', $errno, $err);
        self::$host = $udp ? explode(':', stream_socket_get_name($udp, false))[0] : '127.0.0.1';
        [self::$server, self::$port] = self::startServer([]);
    }

    private static function startServer(array $extraEnv): array
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $env = array_merge(getenv(), ['DEMO_AUTH' => 'on', 'DEMO_USER' => 'u', 'DEMO_PASSWORD' => 'p',
            'PDF_API_TOKENS' => 'ema-dev:abc,wdi-dev:def', 'PHP_CLI_SERVER_WORKERS' => '4'],
            self::$chromium ? ['SNAPPDF_EXECUTABLE_PATH' => self::$chromium] : [], $extraEnv);
        $demo = dirname(__DIR__) . '/demo';
        // Same PHP flags as demo/Dockerfile, so size limits behave as in the image.
        $flags = ['-d', 'upload_max_filesize=5M', '-d', 'post_max_size=21M', '-d', 'memory_limit=256M', '-d', 'display_errors=0', '-d', 'log_errors=1'];
        $server = proc_open([PHP_BINARY, ...$flags, '-S', '0.0.0.0:' . $port, '-t', $demo, $demo . '/index.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, $env);

        for ($i = 0; $i < 50 && !@fsockopen(self::$host, $port); $i++) {
            usleep(100000);
        }

        return [$server, $port];
    }

    private static function stopServer($server): void
    {
        exec('pkill -P ' . (int) proc_get_status($server)['pid'] . ' 2>/dev/null'); // server workers
        proc_terminate($server);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            self::stopServer(self::$server);
        }
    }

    private function request(string $path, string $method = 'POST', ?string $token = 'abc', $json = null, ?int $port = null): array
    {
        $headers = ['Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = "Authorization: Bearer {$token}";
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true, 'timeout' => 60,
            'content' => is_string($json) ? $json : json_encode($json)]]);
        $body = file_get_contents('http://' . self::$host . ':' . ($port ?? self::$port) . $path, false, $ctx);
        preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $m);

        return [(int) $m[1], (string) $body, $http_response_header];
    }

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The multi-worker php -S fixture is not supported on Windows.');
        }
        if (self::$host === '127.0.0.1') {
            $this->markTestSkipped('No non-loopback network address available.');
        }
    }

    private function needsChromium(): void
    {
        if (!is_executable((string) self::$chromium)) {
            $this->markTestSkipped('No Chromium: set SNAPPDF_EXECUTABLE_PATH or run `php snappdf download`.');
        }
    }

    public function testMissingOrWrongTokenIs401WithoutChallenge()
    {
        foreach ([null, 'nope', ''] as $token) {
            [$status, , $headers] = $this->request('/api/pdf', 'POST', $token, ['html' => '<p>x</p>']);
            $this->assertSame(401, $status);
            $this->assertEmpty(preg_grep('/^WWW-Authenticate/i', $headers));
        }
    }

    public function testOtherMethodIs405()
    {
        $this->assertSame(405, $this->request('/api/pdf', 'GET')[0]);
    }

    public function testBadInputIs400()
    {
        $this->assertSame(400, $this->request('/api/pdf', 'POST', 'abc', ['html' => ''])[0]);
        $this->assertSame(400, $this->request('/api/pdf', 'POST', 'abc', 'not json')[0]);
        $this->assertSame(400, $this->request('/api/pdf', 'POST', 'abc', ['html' => '<p>x</p>', 'paper' => 'A3'])[0]);
    }

    public function testTooLargeHtmlIs413()
    {
        $this->assertSame(413, $this->request('/api/pdf', 'POST', 'abc', ['html' => str_repeat('a', 16 * 1024 * 1024 + 1)])[0]);
    }

    public function testValidRequestReturnsPdf()
    {
        $this->needsChromium();
        [$status, $body, $headers] = $this->request('/api/pdf', 'POST', 'def', ['html' => '<h1>Hi</h1>', 'filename' => '../a b.pdf']);
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('%PDF-', $body);
        $this->assertContains('Content-Disposition: attachment; filename="..ab.pdf"', $headers);
    }

    public function testLetterAndLandscapeWork()
    {
        $this->needsChromium();
        [$status, $body] = $this->request('/api/pdf', 'POST', 'abc', ['html' => '<h1>Hi</h1>', 'paper' => 'Letter', 'landscape' => true]);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('#/MediaBox \[0 0 792(\.0+)? 612(\.0+)?\]#', $body);
    }

    public function testBlockedExternalImageDoesNotHang()
    {
        $this->needsChromium();
        [$status, $body] = $this->request('/api/pdf', 'POST', 'abc', ['html' => '<img src="https://example.com/x.png"><p>ok</p>']);
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('%PDF-', $body);
    }

    public function testCompactJsonNearTheHtmlCapIsAcceptedAndOversizedBodyIs413()
    {
        $this->needsChromium();
        // ~12 MB of UTF-8, kept in a comment so the render stays fast. Compact JSON keeps the body near that size...
        $html = '<p>ok</p><!--' . str_repeat('é', 6 * 1024 * 1024) . '-->';
        [$status, $body] = $this->request('/api/pdf', 'POST', 'abc', json_encode(['html' => $html], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('%PDF-', $body);

        // ...while default escaping (\u00e9) triples it past the 20 MB body cap, and the error names that limit.
        [$status, $body] = $this->request('/api/pdf', 'POST', 'abc', json_encode(['html' => $html]));
        $this->assertSame(413, $status);
        $this->assertStringContainsString('Request body', $body);
    }

    public function testExcessConcurrentRequestsGet429WithoutStallingRenders()
    {
        $this->needsChromium();
        $mh = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 8; $i++) {
            $ch = curl_init('http://' . self::$host . ':' . self::$port . '/api/pdf');
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer abc'],
                CURLOPT_POSTFIELDS => json_encode(['html' => "<h1>Job {$i}</h1>"])]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }
        $start = microtime(true);
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 1);
        } while ($running > 0);
        $elapsed = microtime(true) - $start;

        $ok = 0;
        foreach ($handles as $ch) {
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $raw = curl_multi_getcontent($ch);
            $body = substr($raw, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
            $this->assertContains($status, [200, 429], "unexpected status {$status}");
            if ($status === 200) {
                $this->assertStringStartsWith('%PDF-', $body);
                $ok++;
            } else {
                $this->assertMatchesRegularExpression('/^Retry-After: \d+/mi', $raw);
            }
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);

        $this->assertGreaterThanOrEqual(1, $ok);
        // Waiting requests used to hold every worker, so renders stalled until the 15 s wait ran out.
        $this->assertLessThan(12, $elapsed);
    }

    public static function entryPoints(): array
    {
        return ['api' => ['api'], 'form' => ['form']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('entryPoints')]
    public function testRendererMakesNoOutboundRequests(string $entry)
    {
        $this->needsChromium();
        $tcp = stream_socket_server('tcp://' . self::$host . ':0');
        $tcpPort = (int) substr(strrchr(stream_socket_get_name($tcp, false), ':'), 1);
        $udp = stream_socket_server('udp://' . self::$host . ':0', $errno, $err, STREAM_SERVER_BIND);
        $udpPort = (int) substr(strrchr(stream_socket_get_name($udp, false), ':'), 1);
        stream_set_blocking($tcp, false);
        stream_set_blocking($udp, false);

        $t = 'http://' . self::$host . ':' . $tcpPort;
        $html = "<link rel=\"stylesheet\" href=\"{$t}/a.css\"><img src=\"{$t}/b.png\"><iframe src=\"{$t}/c\"></iframe>"
            . "<script>fetch('{$t}/d'); new WebSocket('ws://" . self::$host . ":{$tcpPort}/e');"
            . "var pc = new RTCPeerConnection({iceServers: [{urls: 'stun:" . self::$host . ":{$udpPort}'}]});"
            . "pc.createDataChannel('x'); pc.createOffer().then(function (o) { return pc.setLocalDescription(o); });</script><p>ok</p>";
        if ($entry === 'api') {
            [$status] = $this->request('/api/pdf', 'POST', 'abc', ['html' => $html]);
        } else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'timeout' => 60,
                'header' => ['Content-Type: application/x-www-form-urlencoded', 'Authorization: Basic ' . base64_encode('u:p')],
                'content' => http_build_query(['html' => $html])]]);
            file_get_contents('http://' . self::$host . ':' . self::$port . '/', false, $ctx);
            preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $m);
            $status = (int) $m[1];
        }
        usleep(500000);

        $this->assertSame(200, $status);
        $this->assertFalse(@stream_socket_accept($tcp, 0), 'the renderer opened a TCP connection');
        $this->assertSame('', (string) @stream_socket_recvfrom($udp, 1500), 'the renderer sent a UDP packet');
        fclose($tcp);
        fclose($udp);
    }

    public function testExecutableArgumentsOverrideIsRefused()
    {
        // SNAPPDF_EXECUTABLE_ARGUMENTS replaces the library's whole argument list, including the network block.
        [$server, $port] = self::startServer(['SNAPPDF_EXECUTABLE_ARGUMENTS' => '--headless']);
        try {
            [$status] = $this->request('/api/pdf', 'POST', 'abc', ['html' => '<p>x</p>'], $port);
            $this->assertSame(500, $status);
        } finally {
            self::stopServer($server);
        }
    }

    public function testFormStillAsksForBasicAuth()
    {
        [$status, , $headers] = $this->request('/', 'GET', null);
        $this->assertSame(401, $status);
        $this->assertNotEmpty(preg_grep('/^WWW-Authenticate: Basic/i', $headers));
    }
}
