<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\Realtime;
use PHPUnit\Framework\TestCase;

/** client->realtime->subscribe: resume by Last-Event-ID, duplicate drop, resync, heartbeat, error mapping, idle limit. */
final class RealtimeFeedTest extends TestCase
{
    private int $saved_retry;

    protected function setUp(): void
    {
        $this->saved_retry = Realtime::$default_retry_ms;
        Realtime::$default_retry_ms = 1;
    }

    protected function tearDown(): void
    {
        Realtime::$default_retry_ms = $this->saved_retry;
    }

    private static function frame(string $id, string $rec = 'rec_1'): string
    {
        $data = json_encode([
            'topic' => 'collections.docs.row_inserted', 'eventType' => 'row_inserted',
            'payload' => ['collection' => 'docs', 'id' => $rec], 'occurredAt' => '2026-10-27T10:20:38.969Z', 'eventId' => $id,
        ]);
        return "id: $id\nevent: row_inserted\ndata: $data\n\n";
    }

    private static function ok(string ...$frames): array
    {
        return ['status' => 200, 'body' => "retry: 1\n:ok\n\n" . implode('', $frames), 'error' => ''];
    }

    /**
     * @param list<array{status:int,body:string,error:string}> $responses one per connection; the last repeats
     * @param list<list<string>> $sent header lines of each connection
     */
    private function client(array $responses, array &$sent): K9oClient
    {
        $transport = function (string $m, string $u, array $h, ?string $b) use ($responses, &$sent): array {
            $sent[] = $h;
            $r = $responses[min(count($sent) - 1, count($responses) - 1)];
            return $r + ['location' => null];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    private static function last_event_id(array $headers): ?string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'last-event-id:') === 0) {
                return trim(substr($h, 14));
            }
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    private function take(\Generator $g, int $n): array
    {
        $out = [];
        foreach ($g as $e) {
            $out[] = $e;
            if (count($out) >= $n) {
                break;
            }
        }
        return $out;
    }

    public function testFrameIsYieldedWithEventId(): void
    {
        $sent = [];
        $c = $this->client([self::ok(self::frame('evt_WEb1vGdy8PPuUQYflikoE0', 'rec_4G2o1KvQvTdH'))], $sent);
        $e = $this->take($c->realtime->subscribe('collections.docs.*'), 1)[0];
        $this->assertSame('evt_WEb1vGdy8PPuUQYflikoE0', $e['eventId']);
        $this->assertSame('row_inserted', $e['eventType']);
        $this->assertSame('rec_4G2o1KvQvTdH', $e['payload']['id']);
        $this->assertNull(self::last_event_id($sent[0]));
    }

    public function testReconnectsWithLastEventIdAfterStreamEnds(): void
    {
        $sent = [];
        $c = $this->client([self::ok(self::frame('evt_a'), self::frame('evt_b')), self::ok(self::frame('evt_c'))], $sent);
        $events = $this->take($c->realtime->subscribe('t'), 3);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c'], array_column($events, 'eventId'));
        $this->assertCount(2, $sent);
        $this->assertSame('evt_b', self::last_event_id($sent[1]));
    }

    public function testResentDuplicatesAreDropped(): void
    {
        $sent = [];
        $c = $this->client([
            self::ok(self::frame('evt_a'), self::frame('evt_b')),
            self::ok(self::frame('evt_a'), self::frame('evt_b'), self::frame('evt_c')),
        ], $sent);
        $events = $this->take($c->realtime->subscribe('t'), 3);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c'], array_column($events, 'eventId'));
    }

    public function testResyncCallsHandlerIsNotYieldedAndNextConnectionHasNoLastEventId(): void
    {
        $resync = "event: resync\ndata: {\"reason\":\"cursor-unknown\",\"action\":\"reread-source\"}\n\n";
        $sent = [];
        $c = $this->client([
            self::ok(self::frame('evt_a')),
            ['status' => 200, 'body' => "retry: 1\n" . $resync, 'error' => ''],
            self::ok(self::frame('evt_a', 'rec_again')),
        ], $sent);
        $calls = [];
        $events = $this->take($c->realtime->subscribe('t', null, ['on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 2);
        $this->assertSame([['reason' => 'cursor-unknown', 'action' => 'reread-source']], $calls);
        $this->assertSame(['row_inserted', 'row_inserted'], array_column($events, 'eventType'));
        // evt_a is delivered again after the resync because the dedupe set was cleared with the position.
        $this->assertSame(['evt_a', 'evt_a'], array_column($events, 'eventId'));
        $this->assertSame('evt_a', self::last_event_id($sent[1]));
        $this->assertNull(self::last_event_id($sent[2]));
    }

    public function testResyncWithoutHandlerStillContinues(): void
    {
        $sent = [];
        $c = $this->client([
            ['status' => 200, 'body' => "event: resync\ndata: {\"reason\":\"cursor-unknown\",\"action\":\"reread-source\"}\n\n", 'error' => ''],
            self::ok(self::frame('evt_x')),
        ], $sent);
        $this->assertSame(['evt_x'], array_column($this->take($c->realtime->subscribe('t'), 1), 'eventId'));
    }

    private const HEAD_RESYNC = "event: resync\ndata: {\"reason\":\"cursor-evicted\",\"head\":7,\"action\":\"reread-source\"}\n\n";

    public function testOpeningResyncOnFreshConnectionIsInformational(): void
    {
        $sent = [];
        $c = $this->client([self::ok(self::HEAD_RESYNC, self::frame('evt_a'))], $sent);
        $calls = [];
        $events = $this->take($c->realtime->subscribe('t', null, ['on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 1);
        $this->assertSame(['evt_a'], array_column($events, 'eventId'));
        $this->assertSame([], $calls);
        $this->assertCount(1, $sent, 'no reconnect');
    }

    public function testResyncAfterAnEventIsStillAResync(): void
    {
        $sent = [];
        $c = $this->client([
            self::ok(self::HEAD_RESYNC, self::frame('evt_a'), self::HEAD_RESYNC),
            self::ok(self::HEAD_RESYNC, self::frame('evt_b')),
        ], $sent);
        $calls = [];
        $events = $this->take($c->realtime->subscribe('t', null, ['on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 2);
        $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'eventId'));
        $this->assertSame([['reason' => 'cursor-evicted', 'action' => 'reread-source']], $calls);
        $this->assertCount(2, $sent);
        $this->assertNull(self::last_event_id($sent[1]));
    }

    public function testResyncOnAConnectionThatSentLastEventIdIsStillAResync(): void
    {
        $sent = [];
        $c = $this->client([
            self::ok(self::frame('evt_a')),
            self::ok(self::HEAD_RESYNC),
            self::ok(self::HEAD_RESYNC, self::frame('evt_b')),
        ], $sent);
        $calls = [];
        $events = $this->take($c->realtime->subscribe('t', null, ['on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 2);
        $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'eventId'));
        $this->assertSame('evt_a', self::last_event_id($sent[1]));
        $this->assertCount(1, $calls);
        $this->assertNull(self::last_event_id($sent[2]));
    }

    public function testHeartbeatCommentsAreIgnored(): void
    {
        $sent = [];
        $c = $this->client([['status' => 200, 'body' => "retry: 1\n:ok\n\n:hb\n\n" . self::frame('evt_a') . ":hb\n\n" . self::frame('evt_b'), 'error' => '']], $sent);
        $events = $this->take($c->realtime->subscribe('t'), 2);
        $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'eventId'));
    }

    public function testFramesWithoutEventTypeAreSkipped(): void
    {
        $sent = [];
        $c = $this->client([['status' => 200, 'body' => "data: {\"x\":1}\n\n" . self::frame('evt_a'), 'error' => '']], $sent);
        $this->assertSame(['evt_a'], array_column($this->take($c->realtime->subscribe('t'), 1), 'eventId'));
    }

    public function testClientErrorOnConnectIsThrownOnce(): void
    {
        $sent = [];
        $c = $this->client([['status' => 403, 'body' => '{"code":"K9O_FORBIDDEN","message":"no"}', 'error' => '']], $sent);
        try {
            $this->take($c->realtime->subscribe('t'), 1);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('K9O_FORBIDDEN', $e->code);
        }
        $this->assertCount(1, $sent);
    }

    public function testServerErrorAndTransportErrorAreRetried(): void
    {
        $sent = [];
        $c = $this->client([
            ['status' => 503, 'body' => '{"code":"K9O_UPSTREAM_UNAVAILABLE","message":"x"}', 'error' => ''],
            ['status' => 0, 'body' => '', 'error' => 'boom'],
            self::ok(self::frame('evt_a')),
        ], $sent);
        $this->assertSame(['evt_a'], array_column($this->take($c->realtime->subscribe('t'), 1), 'eventId'));
        $this->assertCount(3, $sent);
    }

    public function testLeavingTheLoopStopsReconnecting(): void
    {
        $sent = [];
        $c = $this->client([self::ok(self::frame('evt_a'))], $sent);
        $g = $c->realtime->subscribe('t');
        foreach ($g as $_) {
            break;
        }
        unset($g);
        $this->assertCount(1, $sent);
    }

    public function testIdleConnectionIsAbandonedAndReconnected(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open unavailable');
        }
        $dir = sys_get_temp_dir() . '/k9o-feed-' . bin2hex(random_bytes(4));
        mkdir($dir);
        // A raw socket server: the first connection gets one frame and is then left silent; the second gets another.
        file_put_contents($dir . '/server.php', <<<'PHP'
<?php
$port = (int) $argv[1];
$dir = $argv[2];
$srv = stream_socket_server("tcp://127.0.0.1:$port");
file_put_contents("$dir/ready", "1");
$n = 0;
$held = [];
$frame = fn (string $id) => "id: $id\nevent: row_inserted\ndata: {\"topic\":\"t\",\"eventType\":\"row_inserted\",\"payload\":{},\"occurredAt\":\"x\",\"eventId\":\"$id\"}\n\n";
while (true) {
    $c = stream_socket_accept($srv, 60);
    if ($c === false) {
        exit(0);
    }
    $req = '';
    while (!str_contains($req, "\r\n\r\n")) {
        $chunk = fread($c, 8192);
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $req .= $chunk;
    }
    $n++;
    $last = preg_match('/^last-event-id:\s*(\S+)/mi', $req, $m) ? $m[1] : '';
    file_put_contents("$dir/last-id-$n", $last);
    fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\nretry: 1\n:ok\n\n");
    if ($n === 1) {
        fwrite($c, $frame('evt_a'));
        $held[] = $c; // no further bytes
    } else {
        fwrite($c, $frame('evt_b'));
        fclose($c);
    }
}
PHP);
        $sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $proc = proc_open([PHP_BINARY, $dir . '/server.php', (string) $port, $dir], [1 => ['file', (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w'], 2 => ['file', (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && !file_exists($dir . '/ready'); $i++) {
                usleep(50000);
            }
            $cfg = new HttpClientConfig(base_url: "http://127.0.0.1:$port", api_key: 'k', project_slug: 'portal');
            $rt = new Realtime($cfg);
            $t0 = microtime(true);
            $events = $this->take($rt->subscribe('t', null, ['idle_timeout_ms' => 500]), 2);
            $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'eventId'));
            $this->assertLessThan(5.0, microtime(true) - $t0);
            $this->assertSame('evt_a', file_get_contents($dir . '/last-id-2'));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
