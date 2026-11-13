<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\Locate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The locate door: sign-in asks the project which region holds the address, and sends the password only to an origin
 * that passes the rule in `Locate`. Same cases as packages/gate/test/locate.test.ts.
 */
final class LocateTest extends TestCase
{
    private const BASE = 'https://acme.api-de01.k9o.io';

    // --- the pure rule ------------------------------------------------------------------------------------------

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function used(): array
    {
        return [
            'a sibling region of the same org, family and apex' => ['https://acme.api-us01.k9o.io', ['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io']],
            "the base's own region" => [self::BASE, ['region' => 'de01', 'origin' => self::BASE]],
            'a trailing slash' => ['https://acme.api-us01.k9o.io', ['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io/']],
        ];
    }

    /** @param array<string, mixed> $answer */
    #[DataProvider('used')]
    public function testUsesTheLocatedOrigin(string $want, array $answer): void
    {
        $this->assertSame($want, Locate::choose_origin(self::BASE, $answer));
    }

    /** @return array<string, array{mixed}> */
    public static function refused(): array
    {
        return [
            'null origin (single host, self-hosted)' => [['region' => 'de01', 'origin' => null]],
            'a missing answer' => [null],
            'http' => [['region' => 'us01', 'origin' => 'http://acme.api-us01.k9o.io']],
            'userinfo' => [['region' => 'us01', 'origin' => 'https://u:p@acme.api-us01.k9o.io']],
            'a port' => [['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io:8443']],
            'a path' => [['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io/x']],
            'a query' => [['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io/?a=1']],
            'a fragment' => [['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io/#x']],
            'another org' => [['region' => 'us01', 'origin' => 'https://evil.api-us01.k9o.io']],
            'another apex' => [['region' => 'us01', 'origin' => 'https://acme.api-us01.evil.io']],
            'another family' => [['region' => 'us01', 'origin' => 'https://acme.api-staging-us01.k9o.io']],
            'a code that differs from region' => [['region' => 'us01', 'origin' => 'https://acme.api-fr01.k9o.io']],
            'a region that is not a code' => [['region' => 'usa', 'origin' => 'https://acme.api-usa.k9o.io']],
            'a host with no region' => [['region' => 'us01', 'origin' => 'https://acme.api.k9o.io']],
            'a region as a subdomain' => [['region' => 'us01', 'origin' => 'https://us01.acme.api-de01.k9o.io']],
            'a look-alike apex' => [['region' => 'us01', 'origin' => 'https://acme.api-us01.k9o.io.evil.io']],
            'a non-string origin' => [['region' => 'us01', 'origin' => 5]],
            'an unparseable origin' => [['region' => 'us01', 'origin' => 'https://acme api-us01.k9o.io']],
        ];
    }

    #[DataProvider('refused')]
    public function testFallsBackToTheBase(mixed $answer): void
    {
        $this->assertSame(self::BASE, Locate::choose_origin(self::BASE, $answer));
    }

    public function testAllowsHttpOnlyWhenTheBaseIsHttpOnLoopbackAndThenOnlyTheSameHost(): void
    {
        $this->assertSame('http://localhost:8080', Locate::choose_origin('http://localhost:8080', ['region' => 'de01', 'origin' => 'http://localhost:8080']));
        $this->assertSame('http://localhost:8080', Locate::choose_origin('http://localhost:8080', ['region' => 'de01', 'origin' => 'http://evil.localhost:8080']));
        $this->assertSame('https://localhost', Locate::choose_origin('https://localhost', ['region' => 'de01', 'origin' => 'http://localhost']));
    }

    public function testUsesTheBaseWhenTheBaseIsNotAGatewayHostShape(): void
    {
        $this->assertSame('https://gw.internal.example', Locate::choose_origin('https://gw.internal.example', ['region' => 'us01', 'origin' => 'https://gw-us01.internal.example']));
    }

    // --- the flow -----------------------------------------------------------------------------------------------

    /** @var list<array{method:string,url:string,headers:list<string>,body:?string}> */
    private array $calls = [];

    private const SESSION = ['accessToken' => 'a', 'refreshToken' => 'r-1', 'expiresAt' => 'x', 'refreshExpiresAt' => 'x'];

    private static function door(string $region, ?string $origin): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => ['region' => $region, 'origin' => $origin], 'meta' => new \stdClass()]), 'location' => null, 'error' => ''];
    }

    private static function ok(mixed $data): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => $data, 'meta' => new \stdClass()]), 'location' => null, 'error' => ''];
    }

    private static function authResult(): array
    {
        return ['user' => ['id' => 'eu_1'], 'session' => self::SESSION];
    }

    /** @param callable(string):array{status:int,body:string,location:?string,error:string} $answer */
    private function client(callable $answer): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($answer): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'headers' => $h, 'body' => $b];
            return $answer($u);
        };
        $cfg = new HttpClientConfig(
            base_url: self::BASE, api_key: 'secret-key', project_slug: 'portal',
            default_headers: ['x-extra' => '1', 'cookie' => 'sid=1'], transport: $transport
        );
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    /** @return list<string> */
    private function urls(): array
    {
        return array_map(fn ($c) => $c['url'], $this->calls);
    }

    private static function isDoor(string $u): bool
    {
        return str_ends_with($u, '/gate/locate');
    }

    public function testSendsOnlyTheEmailToTheDoorThenThePasswordToTheLocatedOrigin(): void
    {
        $c = $this->client(fn ($u) => self::isDoor($u) ? self::door('us01', 'https://acme.api-us01.k9o.io') : self::ok(self::authResult()));
        $c->gate->sign_in('a@b.co', 'pw');
        $this->assertSame([self::BASE . '/@portal/gate/locate', 'https://acme.api-us01.k9o.io/@portal/gate/signin'], $this->urls());
        $this->assertSame('{"email":"a@b.co"}', $this->calls[0]['body']);
        $joined = strtolower(implode("\n", $this->calls[0]['headers']));
        $this->assertStringNotContainsString('authorization', $joined);
        $this->assertStringNotContainsString('cookie', $joined);
        $this->assertStringNotContainsString('secret-key', $joined);
        $this->assertSame('{"email":"a@b.co","password":"pw"}', $this->calls[1]['body']);
    }

    public function testNeverSendsThePasswordToAnOriginThatFailsTheRule(): void
    {
        $c = $this->client(fn ($u) => self::isDoor($u) ? self::door('us01', 'https://evil.example') : self::ok(self::authResult()));
        $c->gate->sign_in('a@b.co', 'pw');
        $this->assertSame(self::BASE . '/@portal/gate/signin', $this->urls()[1]);
        foreach ($this->urls() as $u) {
            $this->assertStringNotContainsString('evil.example', $u);
        }
    }

    public function testUsesTheBaseWhenTheDoorAnswersOriginNull(): void
    {
        $c = $this->client(fn ($u) => self::isDoor($u) ? self::door('de01', null) : self::ok(self::authResult()));
        $c->gate->sign_in('a@b.co', 'pw');
        $this->assertSame(self::BASE . '/@portal/gate/signin', $this->urls()[1]);
    }

    public function testUsesTheBaseWhenTheDoorAnswersAMalformedBody(): void
    {
        $c = $this->client(fn ($u) => self::isDoor($u)
            ? ['status' => 200, 'body' => 'not json', 'location' => null, 'error' => '']
            : self::ok(self::authResult()));
        $c->gate->sign_in('a@b.co', 'pw');
        $this->assertSame(self::BASE . '/@portal/gate/signin', $this->urls()[1]);
    }

    public function testSendsNothingToSignInWhenTheDoorIsDownOrRateLimitedAndThrowsTheDoorsError(): void
    {
        foreach ([[503, 'K9O_GATE_REGION_UNAVAILABLE'], [429, 'K9O_RATE_LIMITED']] as [$status, $code]) {
            $c = $this->client(fn ($u) => ['status' => $status, 'body' => json_encode(['code' => $code, 'message' => 'x', 'context' => new \stdClass(), 'recommendation' => null]), 'location' => null, 'error' => '']);
            try {
                $c->gate->sign_in('a@b.co', 'pw');
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
            }
            $this->assertCount(1, $this->calls);
        }
    }

    public function testUsesTheBaseWhenTheDoorAnswers404(): void
    {
        $c = $this->client(fn ($u) => self::isDoor($u)
            ? ['status' => 404, 'body' => json_encode(['code' => 'K9O_NOT_FOUND', 'message' => 'x', 'context' => new \stdClass(), 'recommendation' => null]), 'location' => null, 'error' => '']
            : self::ok(self::authResult()));
        $out = $c->gate->sign_in('a@b.co', 'pw');
        $this->assertSame([self::BASE . '/@portal/gate/locate', self::BASE . '/@portal/gate/signin'], $this->urls());
        $this->assertSame('r-1', $out->data['session']['refreshToken']);
    }

    public function testStillThrowsWhenTheDoorAnswers429Or503AndSendsNoCredential(): void
    {
        foreach ([429, 503] as $status) {
            $c = $this->client(fn ($u) => ['status' => $status, 'body' => json_encode(['code' => $status === 429 ? 'K9O_RATE_LIMITED' : 'K9O_GATE_REGION_UNAVAILABLE', 'message' => 'x', 'context' => new \stdClass(), 'recommendation' => null]), 'location' => null, 'error' => '']);
            try {
                $c->gate->sign_in('a@b.co', 'pw');
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($status, $e->status);
            }
            $this->assertSame([self::BASE . '/@portal/gate/locate'], $this->urls());
        }
    }

    public function testDoesNotAbsorbA404FromTheSignInRequestItself(): void
    {
        $err = fn (string $code) => ['status' => 404, 'body' => json_encode(['code' => $code, 'message' => 'x', 'context' => new \stdClass(), 'recommendation' => null]), 'location' => null, 'error' => ''];
        $c = $this->client(fn ($u) => self::isDoor($u) ? $err('K9O_NOT_FOUND') : $err('K9O_GATE_USER_NOT_FOUND'));
        try {
            $c->gate->sign_in('a@b.co', 'pw');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_GATE_USER_NOT_FOUND', $e->code);
            $this->assertSame(404, $e->status);
        }
        $this->assertSame([self::BASE . '/@portal/gate/locate', self::BASE . '/@portal/gate/signin'], $this->urls());
    }

    public function testDoesNotCacheTheLocatedOriginTheNextSignInAsksAgain(): void
    {
        $n = 0;
        $c = $this->client(function ($u) use (&$n) {
            if (self::isDoor($u)) {
                $n++;
                return $n === 1 ? self::door('us01', 'https://acme.api-us01.k9o.io') : self::door('fr01', 'https://acme.api-fr01.k9o.io');
            }
            return self::ok(self::authResult());
        });
        $c->gate->sign_in('a@b.co', 'pw');
        $c->gate->sign_in('a@b.co', 'pw');
        $this->assertCount(2, array_filter($this->urls(), self::isDoor(...)));
        $this->assertSame(
            ['https://acme.api-us01.k9o.io/@portal/gate/signin', 'https://acme.api-fr01.k9o.io/@portal/gate/signin'],
            array_values(array_filter($this->urls(), fn ($u) => str_ends_with($u, '/signin')))
        );
    }

    public function testSendsRefreshAndSignOutToTheOriginThatIssuedTheSession(): void
    {
        $c = $this->client(function ($u) {
            if (self::isDoor($u)) {
                return self::door('us01', 'https://acme.api-us01.k9o.io');
            }
            return self::ok(str_ends_with($u, '/signin') ? self::authResult() : ['revoked' => true]);
        });
        $c->gate->sign_in('a@b.co', 'pw');
        $c->gate->refresh_token('r-1');
        $c->gate->sign_out('r-1');
        $this->assertContains('https://acme.api-us01.k9o.io/@portal/gate/refresh', $this->urls());
        $this->assertContains('https://acme.api-us01.k9o.io/@portal/gate/signout', $this->urls());
        $c->gate->refresh_token('r-1');
        $this->assertSame(self::BASE . '/@portal/gate/refresh', end($this->calls)['url']);
    }

    public function testRefreshRotatesTheRefreshTokenAndTheHintFollowsIt(): void
    {
        $c = $this->client(function ($u) {
            if (self::isDoor($u)) {
                return self::door('us01', 'https://acme.api-us01.k9o.io');
            }
            return self::ok(str_ends_with($u, '/signin')
                ? self::authResult()
                : ['accessToken' => 'a2', 'refreshToken' => 'r-2', 'expiresAt' => 'x']);
        });
        $c->gate->sign_in('a@b.co', 'pw');
        $out = $c->gate->refresh_token('r-1');
        $this->assertSame('r-2', $out->data['refreshToken']);
        $c->gate->refresh_token('r-2');
        $this->assertSame(
            ['https://acme.api-us01.k9o.io/@portal/gate/refresh', 'https://acme.api-us01.k9o.io/@portal/gate/refresh'],
            array_values(array_filter($this->urls(), fn ($u) => str_ends_with($u, '/refresh')))
        );
        $c->gate->sign_out('r-1'); // the old secret has no hint any more
        $this->assertSame(self::BASE . '/@portal/gate/signout', end($this->calls)['url']);
    }

    public function testRevokeAllSessionsPostsWithTheBearerAndReturnsTheCount(): void
    {
        $c = $this->client(fn ($u) => self::ok(['revokedCount' => 3]));
        $out = $c->gate->revoke_all_sessions();
        $this->assertSame(3, $out->data['revokedCount']);
        $this->assertCount(1, $this->calls);
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame(self::BASE . '/@portal/auth/sessions/revoke-all', $this->calls[0]['url']);
        $this->assertTrue($this->calls[0]['body'] === null || $this->calls[0]['body'] === '');
        $this->assertStringContainsString('authorization: bearer secret-key', strtolower(implode("\n", $this->calls[0]['headers'])));
    }

    /** @return array<string, array{string}> */
    public static function refusalCodes(): array
    {
        return ['trust zone' => ['K9O_TRUST_ZONE_VIOLATION'], 'project scope' => ['K9O_PROJECT_SCOPE_MISMATCH']];
    }

    #[DataProvider('refusalCodes')]
    public function testRevokeAllSessionsRefusalsAreKErrors(string $code): void
    {
        $c = $this->client(fn ($u) => ['status' => 403, 'body' => json_encode(['code' => $code, 'message' => 'refused', 'context' => new \stdClass()]), 'location' => null, 'error' => '']);
        try {
            $c->gate->revoke_all_sessions();
            $this->fail('expected a KError');
        } catch (KError $e) {
            $this->assertSame($code, $e->code);
            $this->assertSame(403, $e->status);
        }
    }

    /** @return array<string, array{string}> */
    public static function expiredReasons(): array
    {
        return ['replay' => ['replay'], 'revoked' => ['revoked'], 'inactive' => ['inactive'], 'max_length' => ['max_length']];
    }

    #[DataProvider('expiredReasons')]
    public function testARefusedRefreshCarriesTheSessionExpiredReason(string $reason): void
    {
        $c = $this->client(fn ($u) => ['status' => 401, 'body' => json_encode(['code' => 'K9O_SESSION_EXPIRED', 'message' => 'The session has ended.', 'context' => ['reason' => $reason]]), 'location' => null, 'error' => '']);
        try {
            $c->gate->refresh_token('r-1');
            $this->fail('expected a KError');
        } catch (KError $e) {
            $this->assertSame('K9O_SESSION_EXPIRED', $e->code);
            $this->assertSame(401, $e->status);
            $this->assertSame($reason, $e->context['reason']);
        }
    }

    public function testTheHintMapIsBounded(): void
    {
        for ($i = 0; $i < 70; $i++) {
            Locate::remember("rt-bound-$i", 'https://acme.api-us01.k9o.io');
        }
        $this->assertNull(Locate::hint('rt-bound-0'));
        $this->assertSame('https://acme.api-us01.k9o.io', Locate::hint('rt-bound-69'));
        $this->assertLessThanOrEqual(64, Locate::hint_count());
    }

    public function testSignUpAndWhoamiDoNotUseTheDoor(): void
    {
        $c = $this->client(fn ($u) => self::ok(self::authResult()));
        $c->gate->sign_up('a@b.co', 'pw-long-enough-1');
        $c->gate->whoami();
        foreach ($this->urls() as $u) {
            $this->assertFalse(self::isDoor($u));
        }
    }
}
