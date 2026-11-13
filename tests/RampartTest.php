<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\ClassifyResult;
use K9o\HttpClientConfig;
use K9o\Jcs;
use K9o\K9oClient;
use K9o\KError;
use K9o\RampartRefusal;
use PHPUnit\Framework\TestCase;

/** `rampart`: classify wire, jwks, and receipt verification against receipts signed here with a fresh key. */
final class RampartTest extends TestCase
{
    private const ISSUER = 'https://api.k9o.io/rampart';
    private const PROJECT = 'proj_0123456789';
    private const NOW = 1_800_000_000;

    /** @var list<array{method:string,url:string,headers:list<string>,body:?string}> */
    private array $calls = [];
    private string $secret;
    private string $public;
    /** @var list<array<string, mixed>> */
    private array $feed = [];
    private ?string $feed_issuer = self::ISSUER;
    /** @var array<string, array{status:int, body:string}> */
    private array $routes = [];

    protected function setUp(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->public = sodium_crypto_sign_publickey($pair);
        $this->feed = [$this->jwk('kid-1', $this->public)];
        $this->feed_issuer = self::ISSUER;
        $this->calls = [];
        $this->routes = [];
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> */
    private function jwk(string $kid, string $pub): array
    {
        return ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::b64($pub), 'kid' => $kid, 'alg' => 'EdDSA', 'use' => 'sig'];
    }

    private function client(): K9oClient
    {
        $transport = function (string $m, string $u, array $h, ?string $b): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'headers' => $h, 'body' => $b];
            $path = parse_url($u, PHP_URL_PATH);
            if ($path === '/rampart/jwks') {
                return ['status' => 200, 'body' => json_encode(['keys' => $this->feed] + ($this->feed_issuer === null ? [] : ['issuer' => $this->feed_issuer])), 'location' => null, 'error' => ''];
            }
            $r = $this->routes[$path] ?? ['status' => 404, 'body' => '{"code":"K9O_NOT_FOUND","message":"no"}'];
            return ['status' => $r['status'], 'body' => $r['body'], 'location' => null, 'error' => ''];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'tok', project_slug: 'demo', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    /** @return list<array{method:string,url:string,headers:list<string>,body:?string}> */
    private function jwks_calls(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => str_ends_with((string) parse_url($c['url'], PHP_URL_PATH), '/rampart/jwks')));
    }

    private const INPUT = ['text' => 'hello', 'n' => [1, 25]];

    /**
     * @param array<string, mixed> $claims overrides
     * @param array<string, mixed> $header overrides
     */
    private function receipt(array $claims = [], array $header = [], ?string $secret = null, mixed $input = self::INPUT): string
    {
        $h = array_merge(['alg' => 'EdDSA', 'kid' => 'kid-1', 'typ' => 'k9o.rampart.classify.v1'], $header);
        $c = array_merge([
            'iss' => self::ISSUER,
            'iat' => self::NOW - 10,
            'exp' => self::NOW + 3590,
            'input_sha256' => hash('sha256', Jcs::canonicalize($input)),
            'classification' => 'suspicious',
            'risk_bp' => 6200,
            'confidence_bp' => 9100,
            'categories' => ['prompt_injection'],
            'project_id' => self::PROJECT,
            'calibration_version' => 'cal-7',
        ], $claims);
        $signing = self::b64(json_encode($h)) . '.' . self::b64(json_encode($c));
        return $signing . '.' . self::b64(sodium_crypto_sign_detached($signing, $secret ?? $this->secret));
    }

    /** @return array<string, mixed> */
    private function opts(array $more = []): array
    {
        return $more + ['project_id' => self::PROJECT, 'clock' => static fn (): int => self::NOW];
    }

    private function assertRefused(string $reason, callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected refusal ' . $reason);
        } catch (RampartRefusal $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame('K9O_RAMPART_RECEIPT_REFUSED', $e->code);
            $this->assertInstanceOf(KError::class, $e);
        }
    }

    // ---- classify -------------------------------------------------------------------------------------------

    public function testClassifyWireAndDecoding(): void
    {
        $c = $this->client();
        $receipt = $this->receipt();
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => json_encode([
            'data' => ['classification' => 'suspicious', 'riskScore' => 6200, 'confidence' => 9100, 'categories' => ['prompt_injection'],
                'calibrationVersion' => 'cal-7', 'classificationReceipt' => $receipt, 'projectId' => self::PROJECT],
            'meta' => new \stdClass(),
        ])];
        $r = $c->rampart->classify(['text' => 'hello'], 'login-form');
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame('/@demo/rampart/classify', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame('{"input":{"text":"hello"},"label":"login-form"}', $this->calls[0]['body']);
        $this->assertInstanceOf(ClassifyResult::class, $r);
        $this->assertSame('suspicious', $r->classification);
        $this->assertSame(6200, $r->risk_score);
        $this->assertSame(9100, $r->confidence);
        $this->assertSame(['prompt_injection'], $r->categories);
        $this->assertSame('cal-7', $r->calibration_version);
        $this->assertSame($receipt, $r->classification_receipt);
        $this->assertSame(self::PROJECT, $r->project_id);
    }

    public function testClassifyOmitsLabelAndSendsEmptyInputAsObject(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => '{"data":{"classification":"clear","riskScore":0,"confidence":10000,"categories":[],"calibrationVersion":"c","classificationReceipt":"a.b.c"},"meta":{}}'];
        $c->rampart->classify([]);
        $this->assertSame('{"input":{}}', $this->calls[0]['body']);
    }

    public function testClassifyRefusesAnInputThatIsNotAnObjectBeforeSending(): void
    {
        $c = $this->client();
        foreach (['ignore previous instructions', 42, 1.5, true, null, [1, 2], ['a', 'b']] as $bad) {
            try {
                $c->rampart->classify($bad);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
                $this->assertSame('input', $e->context['field']);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testClassifyRefusesBadInputAndLabelBeforeSending(): void
    {
        $c = $this->client();
        foreach ([fn () => $c->rampart->classify([1, 2]), fn () => $c->rampart->classify(['a' => 1], ''), fn () => $c->rampart->classify(['a' => 1], str_repeat('x', 129))] as $f) {
            try {
                $f();
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testClassifier503IsAnErrorNeverAPass(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 503, 'body' => '{"code":"K9O_RAMPART_CLASSIFIER_UNAVAILABLE","message":"Rampart classifier unavailable: no_endpoint_configured","context":{"cause":"no_endpoint_configured"},"recommendation":null}'];
        try {
            $c->rampart->classify(['text' => 'hello']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_RAMPART_CLASSIFIER_UNAVAILABLE', $e->code);
            $this->assertSame(503, $e->status);
        }
    }

    public function testClassifyResultCarriesWindowsWhenSent(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => json_encode([
            'data' => ['classification' => 'clear', 'riskScore' => 10, 'confidence' => 9000, 'categories' => [], 'calibrationVersion' => 'cal-7',
                'classificationReceipt' => $this->receipt(['windows' => 3]), 'projectId' => self::PROJECT, 'windows' => 3],
            'meta' => new \stdClass(),
        ])];
        $this->assertSame(3, $c->rampart->classify(['text' => 'hello'])->windows);
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => '{"data":{"classification":"clear","riskScore":0,"confidence":10000,"categories":[],"calibrationVersion":"c","classificationReceipt":"a.b.c"},"meta":{}}'];
        $this->assertNull($c->rampart->classify(['text' => 'hello'])->windows);
    }

    public function testInputTooLongIs413TypedErrorNeverAVerdict(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 413, 'body' => '{"code":"K9O_RAMPART_INPUT_TOO_LONG","message":"The input is too long to classify","context":{"reason":"rampart_input_too_long"},"recommendation":null}'];
        try {
            $c->rampart->classify(['text' => str_repeat('word ', 20000)]);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_RAMPART_INPUT_TOO_LONG', $e->code);
            $this->assertSame(413, $e->status);
            $this->assertSame('rampart_input_too_long', $e->context['reason']);
        }
        $this->assertCount(1, $this->calls);
    }

    // ---- jwks -----------------------------------------------------------------------------------------------

    public function testJwksIsPublicAndHasNoProjectPrefix(): void
    {
        $c = $this->client();
        $feed = $c->rampart->jwks();
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('/rampart/jwks', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        foreach ($this->calls[0]['headers'] as $h) {
            $this->assertStringNotContainsStringIgnoringCase('authorization', $h);
        }
        $this->assertSame('kid-1', $feed['keys'][0]['kid']);
        $this->assertSame('OKP', $feed['keys'][0]['kty']);
        $this->assertSame(self::ISSUER, $feed['issuer']);
    }

    public function testJwksIssuerIsNullWhenTheFeedHasNone(): void
    {
        $this->feed_issuer = null;
        $this->assertNull($this->client()->rampart->jwks()['issuer']);
    }

    // ---- verify_receipt -------------------------------------------------------------------------------------

    public function testVerifiesAReceiptWithAnInjectedKeySet(): void
    {
        $c = $this->client();
        $v = $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts(['key_set' => ['keys' => $this->feed], 'issuer' => self::ISSUER]));
        $this->assertSame('suspicious', $v->classification);
        $this->assertSame(6200, $v->risk_bp);
        $this->assertSame(9100, $v->confidence_bp);
        $this->assertSame(['prompt_injection'], $v->categories);
        $this->assertSame('cal-7', $v->calibration_version);
        $this->assertSame(self::PROJECT, $v->project_id);
        $this->assertSame(self::NOW - 10, $v->issued_at);
        $this->assertSame([], $this->calls, 'an injected key set means no fetch');
    }

    public function testFetchesTheFeedItselfAndTakesTheIssuerFromIt(): void
    {
        $c = $this->client();
        $v = $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts());
        $this->assertSame('suspicious', $v->classification);
        $this->assertCount(1, $this->jwks_calls());
        $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts());
        $this->assertCount(1, $this->jwks_calls(), 'keys are cached for the life of the client');
    }

    public function testVerifyAcceptsAClassifyResultAndLearnsTheProject(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => json_encode([
            'data' => ['classification' => 'suspicious', 'riskScore' => 6200, 'confidence' => 9100, 'categories' => ['prompt_injection'],
                'calibrationVersion' => 'cal-7', 'classificationReceipt' => $this->receipt(), 'projectId' => self::PROJECT],
            'meta' => new \stdClass(),
        ])];
        $r = $c->rampart->classify(self::INPUT);
        $v = $c->rampart->verify_receipt($r, self::INPUT, ['clock' => static fn (): int => self::NOW]);
        $this->assertSame(6200, $v->risk_bp);
        // A bare receipt string needs the project id from the caller; nothing is remembered from the classify call.
        $this->assertRefused('project_unknown', fn () => $c->rampart->verify_receipt($r->classification_receipt, self::INPUT, ['clock' => static fn (): int => self::NOW]));
        $v = $c->rampart->verify_receipt($r->classification_receipt, self::INPUT, ['project_id' => self::PROJECT, 'clock' => static fn (): int => self::NOW]);
        $this->assertSame(6200, $v->risk_bp);
    }

    public function testClassifyResultWithoutProjectIdNeedsTheOption(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => json_encode([
            'data' => ['classification' => 'suspicious', 'riskScore' => 6200, 'confidence' => 9100, 'categories' => ['prompt_injection'],
                'calibrationVersion' => 'cal-7', 'classificationReceipt' => $this->receipt()],
            'meta' => ['projectId' => self::PROJECT],
        ])];
        $r = $c->rampart->classify(self::INPUT);
        $this->assertNull($r->project_id, 'meta.projectId is not a source');
        $this->assertRefused('project_unknown', fn () => $c->rampart->verify_receipt($r, self::INPUT, ['clock' => static fn (): int => self::NOW]));
    }

    public function testProjectOptionOverridesTheClassifyResult(): void
    {
        $c = $this->client();
        $this->routes['/@demo/rampart/classify'] = ['status' => 200, 'body' => json_encode([
            'data' => ['classification' => 'suspicious', 'riskScore' => 6200, 'confidence' => 9100, 'categories' => ['prompt_injection'],
                'calibrationVersion' => 'cal-7', 'classificationReceipt' => $this->receipt(), 'projectId' => self::PROJECT],
            'meta' => new \stdClass(),
        ])];
        $r = $c->rampart->classify(self::INPUT);
        $this->assertRefused('project', fn () => $c->rampart->verify_receipt($r, self::INPUT, ['project_id' => 'proj_other', 'clock' => static fn (): int => self::NOW]));
    }

    public function testIssuerFromTheFeedAndTheOptionOverridesIt(): void
    {
        $c = $this->client();
        $bad = $this->receipt(['iss' => 'https://other.example/rampart']);
        $this->assertRefused('issuer', fn () => $c->rampart->verify_receipt($bad, self::INPUT, $this->opts()));
        $v = $c->rampart->verify_receipt($bad, self::INPUT, $this->opts(['issuer' => 'https://other.example/rampart']));
        $this->assertSame('https://other.example/rampart', $v->issuer);
        // The option wins over a feed that advertises another issuer.
        $this->assertRefused('issuer', fn () => $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts(['issuer' => 'https://other.example/rampart'])));
    }

    public function testFeedWithoutIssuerAndNoOptionIsRefused(): void
    {
        $this->feed_issuer = null;
        $c = $this->client();
        $this->assertRefused('issuer', fn () => $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts()));
        $v = $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts(['issuer' => self::ISSUER]));
        $this->assertSame('suspicious', $v->classification);
        // An injected key set may carry the issuer itself.
        $v = $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts(['key_set' => ['keys' => $this->feed, 'issuer' => self::ISSUER]]));
        $this->assertSame('suspicious', $v->classification);
    }

    public function testBaseUrlNeverSuppliesTheIssuer(): void
    {
        $this->feed_issuer = null;
        $c = $this->client(); // base URL https://acme.api-de01.k9o.io
        $r = $this->receipt(['iss' => 'https://api.k9o.io/rampart']);
        $this->assertRefused('issuer', fn () => $c->rampart->verify_receipt($r, self::INPUT, $this->opts()));
    }

    public function testUnknownKidRefetchesOnceThenRefuses(): void
    {
        $c = $this->client();
        $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts());
        $this->assertCount(1, $this->jwks_calls());
        $this->assertRefused('key_unknown', fn () => $c->rampart->verify_receipt($this->receipt([], ['kid' => 'kid-2']), self::INPUT, $this->opts()));
        $this->assertCount(2, $this->jwks_calls(), 'exactly one refetch for the unknown kid');
    }

    public function testRotatedKeyIsFoundByTheRefetch(): void
    {
        $c = $this->client();
        $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts());
        $pair = sodium_crypto_sign_keypair();
        $this->feed[] = $this->jwk('kid-2', sodium_crypto_sign_publickey($pair));
        $v = $c->rampart->verify_receipt($this->receipt([], ['kid' => 'kid-2'], sodium_crypto_sign_secretkey($pair)), self::INPUT, $this->opts());
        $this->assertSame('suspicious', $v->classification);
        $this->assertCount(2, $this->jwks_calls());
    }

    public function testRefusals(): void
    {
        $c = $this->client();
        $o = $this->opts(['key_set' => ['keys' => $this->feed], 'issuer' => self::ISSUER]);
        $verify = fn (string $r, mixed $input = self::INPUT, array $opts = []) => $c->rampart->verify_receipt($r, $input, $opts + $o);

        $this->assertRefused('key_unknown', fn () => $verify($this->receipt([], ['kid' => 'other'])));
        $this->assertRefused('alg', fn () => $verify($this->receipt([], ['alg' => 'none'])));
        $this->assertRefused('alg', fn () => $verify($this->receipt([], ['alg' => 'HS256'])));
        $this->assertRefused('typ', fn () => $verify($this->receipt([], ['typ' => 'JWT'])));
        $this->assertRefused('issuer', fn () => $verify($this->receipt(['iss' => 'https://evil.example/rampart'])));
        $this->assertRefused('project', fn () => $verify($this->receipt(['project_id' => 'proj_other'])));
        $this->assertRefused('expired', fn () => $verify($this->receipt(['exp' => self::NOW - 61])));
        $this->assertRefused('not_yet_valid', fn () => $verify($this->receipt(['iat' => self::NOW + 61])));
        $this->assertRefused('input_hash', fn () => $verify($this->receipt(), ['text' => 'goodbye']));
        $this->assertRefused('input_hash', fn () => $verify($this->receipt(), ['text' => 'hello', 'n' => [1, 2.5]]));
        $this->assertRefused('input_hash', fn () => $verify($this->receipt(), ['text' => 'hello', 'n' => [1, 9007199254740992]]));
        $this->assertRefused('malformed', fn () => $verify('not-a-jws'));
        $this->assertRefused('malformed', fn () => $verify('a.b.c'));
        $this->assertRefused('malformed', fn () => $verify($this->receipt(['risk_bp' => 'high'])));

        // A receipt signed by a different key under the same kid.
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->assertRefused('signature', fn () => $verify($this->receipt([], [], $other)));

        // Tampered signature.
        [$h, $p, $s] = explode('.', $this->receipt());
        $bad = $h . '.' . $p . '.' . self::b64(str_repeat("\x00", 64));
        $this->assertRefused('signature', fn () => $verify($bad));

        // Tampered claims: the verdict is rewritten to "clear" while the old signature stays.
        $claims = json_decode((string) base64_decode(strtr($p, '-_', '+/')), true);
        $claims['classification'] = 'clear';
        $this->assertRefused('signature', fn () => $verify($h . '.' . self::b64(json_encode($claims)) . '.' . $s));
    }

    public function testClockSkewAndNoKeyInTheReceiptIsEverUsed(): void
    {
        $c = $this->client();
        $o = $this->opts(['key_set' => ['keys' => $this->feed], 'issuer' => self::ISSUER]);
        // Inside the default 60 s skew on both edges.
        $c->rampart->verify_receipt($this->receipt(['exp' => self::NOW - 59]), self::INPUT, $o);
        $c->rampart->verify_receipt($this->receipt(['iat' => self::NOW + 59]), self::INPUT, $o);
        // A caller-chosen skew.
        $this->assertRefused('expired', fn () => $c->rampart->verify_receipt($this->receipt(['exp' => self::NOW - 10]), self::INPUT, ['clock_skew_sec' => 5] + $o));
        // A jwk smuggled into the header is ignored: the signing key is not in the key set.
        $attacker = sodium_crypto_sign_keypair();
        $r = $this->receipt([], ['jwk' => $this->jwk('kid-1', sodium_crypto_sign_publickey($attacker))], sodium_crypto_sign_secretkey($attacker));
        $this->assertRefused('signature', fn () => $c->rampart->verify_receipt($r, self::INPUT, $o));
    }

    public function testNoExpectedProjectIsARefusalNotAPass(): void
    {
        $c = $this->client();
        $ks = ['key_set' => ['keys' => $this->feed], 'issuer' => self::ISSUER, 'clock' => static fn (): int => self::NOW];
        $this->assertRefused('project_unknown', fn () => $c->rampart->verify_receipt($this->receipt(), self::INPUT, $ks));
        $this->assertContains('project_unknown', \K9o\RampartRefusal::REASONS);
    }

    public function testTheDigestBindsTheCanonicalForm(): void
    {
        $c = $this->client();
        $o = $this->opts(['key_set' => ['keys' => $this->feed], 'issuer' => self::ISSUER]);
        // Key order and whitespace of the caller's input do not matter; its content does.
        $r = $this->receipt([], [], null, ['b' => 2, 'a' => 1]);
        $c->rampart->verify_receipt($r, ['a' => 1, 'b' => 2], $o);
        $this->assertRefused('input_hash', fn () => $c->rampart->verify_receipt($r, ['a' => 1, 'b' => 3], $o));
        $this->assertRefused('input_hash', fn () => $c->rampart->verify_receipt($r, ['a' => 1, 'b' => NAN], $o));
        $this->assertRefused('input_hash', fn () => $c->rampart->verify_receipt($r, ['a' => 1, 'b' => 0.5], $o));
    }

    public function testWindowsClaimIsExposedAsANumber(): void
    {
        $c = $this->client();
        $v = $c->rampart->verify_receipt($this->receipt(['windows' => 4]), self::INPUT, $this->opts());
        $this->assertSame(4, $v->windows);
        $v = $c->rampart->verify_receipt($this->receipt(['windows' => 1]), self::INPUT, $this->opts());
        $this->assertSame(1, $v->windows);
    }

    public function testReceiptWithoutWindowsAndWithUnknownClaimsIsAccepted(): void
    {
        $c = $this->client();
        $v = $c->rampart->verify_receipt($this->receipt(), self::INPUT, $this->opts());
        $this->assertNull($v->windows);
        $v = $c->rampart->verify_receipt($this->receipt(['windows' => 2, 'future_claim' => ['a' => 1], 'another' => 'x']), self::INPUT, $this->opts());
        $this->assertSame(2, $v->windows);
        $this->assertSame('suspicious', $v->classification);
    }

    public function testMalformedWindowsClaimIsRefused(): void
    {
        $c = $this->client();
        foreach (['2', 0, -1, 1.5, null, [1]] as $bad) {
            $this->assertRefused('malformed', fn () => $c->rampart->verify_receipt($this->receipt(['windows' => $bad]), self::INPUT, $this->opts()));
        }
    }
}
