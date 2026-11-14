<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\Jcs;
use PHPUnit\Framework\TestCase;

/** The Kilimanjaro JCS code-point profile: shared vectors, key order, escapes and the refusals. */
final class JcsTest extends TestCase
{
    /** @return array<string, array{mixed, ?string, ?string}> */
    public static function cases(): array
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/fixtures/jcs-codepoint-cases.json'), true);
        $out = [];
        foreach ($doc['cases'] as $c) {
            $out[$c['name']] = [$c['input'], $c['expectCanonical'] ?? null, $c['expectError'] ?? null];
        }
        return $out;
    }

    /** @dataProvider cases */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testSharedCases(mixed $input, ?string $canonical, ?string $error): void
    {
        if ($error !== null) {
            $this->expectException(\InvalidArgumentException::class);
            Jcs::canonicalize($input);
            return;
        }
        $this->assertSame($canonical, Jcs::canonicalize($input));
    }

    public function testEveryCaseIsPresent(): void
    {
        $this->assertCount(25, self::cases());
    }

    public function testKeysSortByUtf8BytesNotUtf16Units(): void
    {
        // U+FB00 is one UTF-16 unit above the surrogates; U+1F600 sorts after it by code point.
        $this->assertSame("{\"\u{FB00}\":2,\"\u{1F600}\":1}", Jcs::canonicalize(["\u{1F600}" => 1, "\u{FB00}" => 2]));
        $this->assertSame('{"1":"a","10":"b","2":"c"}', Jcs::canonicalize(['2' => 'c', '10' => 'b', '1' => 'a']));
    }

    public function testWholeFloatsAreIntegersAndFractionsAreRefused(): void
    {
        $this->assertSame('1', Jcs::canonicalize(1.0));
        $this->assertSame('0', Jcs::canonicalize(-0.0));
        $this->assertSame('-7', Jcs::canonicalize(-7.0));
        foreach ([0.5, 2.5, 1e21, 9007199254740992.0, PHP_INT_MAX] as $bad) {
            try {
                Jcs::canonicalize(['n' => $bad]);
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEscapesAndLiterals(): void
    {
        $this->assertSame("\"\\u0000\\u001f\\b\\t\\n\\f\\r\\\"\\\\/\u{e9}\"", Jcs::canonicalize("\x00\x1f\x08\x09\x0a\x0c\x0d\"\\/\u{e9}"));
        $this->assertSame('[]', Jcs::canonicalize([]));
        $this->assertSame('{}', Jcs::canonicalize(new \stdClass()));
        $this->assertSame('{"a":[1,2,{"b":null}],"c":true}', Jcs::canonicalize(['c' => true, 'a' => [1, 2, ['b' => null]]]));
    }

    public function testRefusesNanInfinityAndBadUtf8(): void
    {
        foreach ([NAN, INF, -INF] as $bad) {
            try {
                Jcs::canonicalize(['n' => $bad]);
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        Jcs::canonicalize("\xff");
    }
}
