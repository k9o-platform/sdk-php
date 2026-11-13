<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpTransport;
use PHPUnit\Framework\TestCase;

/** A whole response may take 120 s and a connection 10 s, as in the Python SDK. */
final class HttpTimeoutTest extends TestCase
{
    public function testTimeoutsMatchThePythonSdk(): void
    {
        $c = new \ReflectionClass(HttpTransport::class);
        $this->assertSame(120, $c->getConstant('TIMEOUT_SECONDS'));
        $this->assertSame(10, $c->getConstant('CONNECT_TIMEOUT_SECONDS'));
    }

    public function testBothTransportsUseTheConstants(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/HttpTransport.php');
        $this->assertStringContainsString('CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS', $src);
        $this->assertStringContainsString('CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS', $src);
        $this->assertStringContainsString("'timeout' => self::TIMEOUT_SECONDS", $src);
    }
}
