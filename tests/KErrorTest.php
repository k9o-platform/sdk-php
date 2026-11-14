<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\KError;
use K9o\RetryConfig;
use PHPUnit\Framework\TestCase;

class KErrorTest extends TestCase
{
    public function testConstructsWithRequiredFields(): void
    {
        $e = new KError('K9O_INVALID_FIELD_VALUE', 'bad');
        $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
        $this->assertSame('bad', $e->getMessage());
        $this->assertSame([], $e->context);
        $this->assertNull($e->recommendation);
        $this->assertNull($e->status);
    }

    public function testIsThrowable(): void
    {
        $this->expectException(KError::class);
        throw new KError('X', 'y');
    }

    public function testToStringIncludesStatus(): void
    {
        $e = new KError('K9O_TIER_CAP_HIT', 'cap', [], null, 429);
        $s = (string) $e;
        $this->assertStringContainsString('K9O_TIER_CAP_HIT', $s);
        $this->assertStringContainsString('429', $s);
    }

    public function testWithRecommendation(): void
    {
        $e = (new KError('X', 'y'))->withRecommendation('do this');
        $this->assertSame('do this', $e->recommendation);
    }

    public function testFromWireRehydration(): void
    {
        $e = KError::fromWire([
            'code' => 'K9O_TIER_CAP_HIT',
            'message' => 'cap',
            'context' => ['dim' => 'mau'],
            'recommendation' => 'upgrade',
            'requestId' => 'req_x',
        ], 429);
        $this->assertSame('K9O_TIER_CAP_HIT', $e->code);
        $this->assertSame(429, $e->status);
        $this->assertSame('req_x', $e->request_id);
        $this->assertSame(['dim' => 'mau'], $e->context);
    }

    /** @return array<string, array{0: mixed, 1: ?string, 2: ?float}> */
    public static function recommendationShapes(): array
    {
        return [
            'object action' => [['action' => 'Open Billing and settle the outstanding wallet balance to lift the suspension.'], 'Open Billing and settle the outstanding wallet balance to lift the suspension.', null],
            'object retry+note' => [['retryAfterSec' => 30, 'note' => 'retry'], 'retry', 30.0],
            'object action wins over note' => [['action' => 'a', 'note' => 'n', 'retryAfterSec' => 1.5], 'a', 1.5],
            'object negative retry' => [['note' => 'n', 'retryAfterSec' => -1], 'n', null],
            'object non-numeric retry' => [['note' => 'n', 'retryAfterSec' => '5'], 'n', null],
            'null' => [null, null, null],
            'string' => ['upgrade', 'upgrade', null],
            'number' => [42, null, null],
            'array' => [['a', 'b'], null, null],
            'empty object' => [[], null, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('recommendationShapes')]
    public function testFromWireRecommendationShapes(mixed $rec, ?string $expected, ?float $retry): void
    {
        $e = KError::fromWire([
            'code' => 'K9O_READ_ONLY_SUSPENDED',
            'message' => 'suspended',
            'context' => ['x' => 1],
            'recommendation' => $rec,
        ], 403);
        $this->assertSame('K9O_READ_ONLY_SUSPENDED', $e->code);
        $this->assertSame('suspended', $e->getMessage());
        $this->assertSame(403, $e->status);
        $this->assertSame(['x' => 1], $e->context);
        $this->assertSame($expected, $e->recommendation);
        $this->assertSame($retry, $e->retry_after_sec);
    }

    public function testWithRecommendationKeepsRetryAfter(): void
    {
        $e = (new KError('X', 'y', [], null, 429, null, 7.0))->withRecommendation('r');
        $this->assertSame(7.0, $e->retry_after_sec);
    }

    /** Send one request through a fake transport answering `$status` with `$body` and the given response headers. */
    private function requestIdOfError(string $body, array $headers, int $status = 404): ?string
    {
        $transport = fn (string $m, string $u, array $h, ?string $b): array => [
            'status' => $status, 'body' => $body, 'location' => null, 'error' => '', 'headers' => $headers,
        ];
        $cfg = new HttpClientConfig(
            base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', transport: $transport,
            retry_config: new RetryConfig(0, 'none', 0, 0)
        );
        try {
            HttpTransport::request($cfg, 'GET', '/things/1');
        } catch (KError $e) {
            $this->assertSame($status, $e->status);
            return $e->request_id;
        }
        $this->fail('expected a KError');
    }

    private const NOT_FOUND = '{"code":"K9O_NOT_FOUND","message":"no such thing","context":{},"recommendation":null}';

    public function testRequestIdFromResponseHeader(): void
    {
        $this->assertSame('req_abc', $this->requestIdOfError(self::NOT_FOUND, ['x-k9o-request-id' => 'req_abc']));
    }

    public function testBodyRequestIdWinsOverHeader(): void
    {
        $body = '{"code":"K9O_NOT_FOUND","message":"no such thing","requestId":"req_body"}';
        $this->assertSame('req_body', $this->requestIdOfError($body, ['x-k9o-request-id' => 'req_header']));
    }

    public function testNoRequestIdWithoutHeaderOrBody(): void
    {
        $this->assertNull($this->requestIdOfError(self::NOT_FOUND, []));
    }

    public function testRequestIdHeaderNameIsCaseInsensitive(): void
    {
        $this->assertSame('req_abc', $this->requestIdOfError(self::NOT_FOUND, ['X-K9O-Request-Id' => 'req_abc']));
    }

    public function testFromWireTakesHeaderRequestId(): void
    {
        $this->assertSame('req_h', KError::fromWire(['code' => 'X', 'message' => 'm'], 404, 'req_h')->request_id);
        $this->assertSame('req_b', KError::fromWire(['code' => 'X', 'message' => 'm', 'requestId' => 'req_b'], 404, 'req_h')->request_id);
        $this->assertNull(KError::fromWire(['code' => 'X', 'message' => 'm'], 404)->request_id);
    }
}
