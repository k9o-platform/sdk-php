<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use PHPUnit\Framework\TestCase;

/** `custody->status()`: wire shape and the optional `hsm` key. */
final class CustodyTest extends TestCase
{
    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];

    private function client(string $data): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($data): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'body' => $b];
            return ['status' => 200, 'body' => '{"data":' . $data . ',"meta":{}}', 'location' => null, 'error' => ''];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'demo', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    public function testStatusWithoutHsmKeyReadsAsNull(): void
    {
        $c = $this->client('{"mode":"PLATFORM_MANAGED","attached":false,"provider":null,"lastJob":null}');
        $r = $c->custody->status();
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('/@demo/custody/status', parse_url($this->calls[0]['url'])['path']);
        $this->assertNull($this->calls[0]['body']);
        $this->assertSame('PLATFORM_MANAGED', $r->data['mode']);
        $this->assertFalse($r->data['attached']);
        $this->assertNull($r->data['provider']);
        $this->assertNull($r->data['lastJob']);
        $this->assertArrayHasKey('hsm', $r->data);
        $this->assertNull($r->data['hsm']);
    }

    public function testStatusWithHsm(): void
    {
        $c = $this->client('{"mode":"HYOK","attached":true,"provider":"hsm","lastJob":null,"hsm":{"vendor":"aws-cloudhsm","clusterId":"cluster-1234567890abcdef","region":"de01","attestation":{"status":null,"verifiedAt":null},"keys":null}}');
        $r = $c->custody->status();
        $this->assertSame('hsm', $r->data['provider']);
        $this->assertSame('aws-cloudhsm', $r->data['hsm']['vendor']);
        $this->assertSame('cluster-1234567890abcdef', $r->data['hsm']['clusterId']);
        $this->assertSame('de01', $r->data['hsm']['region']);
        $this->assertNull($r->data['hsm']['attestation']['status']);
        $this->assertNull($r->data['hsm']['attestation']['verifiedAt']);
        $this->assertNull($r->data['hsm']['keys']);
    }
}
