<?php

namespace Test\Snappdf;

use PHPUnit\Framework\TestCase;

// Drives demo/index.php through a real `php -S` server. Render tests need Chromium (SNAPPDF_EXECUTABLE_PATH).
class ApiTest extends TestCase
{
    private static $server;
    private static int $port;
    private static string $host;

    public static function setUpBeforeClass(): void
    {
        // The server answers 404 to loopback callers (that is Chromium), so tests must connect from a non-loopback address.
        $udp = @stream_socket_client('udp://192.0.2.1:9', $errno, $err);
        self::$host = $udp ? explode(':', stream_socket_get_name($udp, false))[0] : '127.0.0.1';
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $env = array_merge(getenv(), ['DEMO_AUTH' => 'on', 'DEMO_USER' => 'u', 'DEMO_PASSWORD' => 'p',
            'PDF_API_TOKENS' => 'ema-dev:abc,wdi-dev:def', 'PHP_CLI_SERVER_WORKERS' => '4']);
        $demo = dirname(__DIR__) . '/demo';
        self::$server = proc_open([PHP_BINARY, '-d', 'post_max_size=21M', '-S', '0.0.0.0:' . self::$port, '-t', $demo, $demo . '/index.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, $env);

        for ($i = 0; $i < 50 && !@fsockopen(self::$host, self::$port); $i++) {
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        exec('pkill -P ' . (int) proc_get_status(self::$server)['pid'] . ' 2>/dev/null'); // server workers
        proc_terminate(self::$server);
    }

    private function request(string $path, string $method = 'POST', ?string $token = 'abc', $json = null): array
    {
        $headers = ['Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = "Authorization: Bearer {$token}";
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true, 'timeout' => 60,
            'content' => is_string($json) ? $json : json_encode($json)]]);
        $body = file_get_contents('http://' . self::$host . ':' . self::$port . $path, false, $ctx);
        preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $m);

        return [(int) $m[1], (string) $body, $http_response_header];
    }

    protected function setUp(): void
    {
        if (self::$host === '127.0.0.1') {
            $this->markTestSkipped('No non-loopback network address available.');
        }
    }

    private function needsChromium(): void
    {
        if (!is_executable((string) getenv('SNAPPDF_EXECUTABLE_PATH'))) {
            $this->markTestSkipped('Set SNAPPDF_EXECUTABLE_PATH to a Chromium binary.');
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

    public function testFormStillAsksForBasicAuth()
    {
        [$status, , $headers] = $this->request('/', 'GET', null);
        $this->assertSame(401, $status);
        $this->assertNotEmpty(preg_grep('/^WWW-Authenticate: Basic/i', $headers));
    }
}
