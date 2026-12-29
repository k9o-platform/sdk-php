<?php

declare(strict_types=1);

namespace K9o;

/**
 * Strict Ed25519 signature verification (RFC 8032, section 5.1.7).
 *
 * libsodium evaluates the signature equation, but only after `refusal` has passed the public key and the signature, so
 * which keys and signatures are refused is decided here and does not depend on the libsodium release that PHP was built
 * with. Refused, in this order: a signature that is not 64 bytes, a key that is not 32 bytes, a key that is not the
 * canonical encoding of a point on the curve, a key of small order (one signature can verify for any message under such
 * a key), an R that is not the canonical encoding of a point on the curve, and an S that is not below the group order.
 *
 * The field arithmetic is plain PHP, because the SDK requires neither GMP nor BCMath. A field element is 32 limbs of
 * 8 bits, least significant first, so every intermediate value also fits a 32-bit integer. Only public values are
 * handled, so nothing here needs to run in constant time.
 *
 * @internal
 */
final class Ed25519
{
    public const SIGNATURE_LENGTH = 'signature_length';
    public const KEY_LENGTH = 'key_length';
    public const KEY_ENCODING = 'key_encoding';
    public const KEY_SMALL_ORDER = 'key_small_order';
    public const R_ENCODING = 'r_encoding';
    public const S_RANGE = 's_range';

    /** The field prime 2^255 - 19, big-endian. */
    private const P = '7fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffed';
    /** The order of the base point, big-endian. */
    private const L = '1000000000000000000000000000000014def9dea2f79cd65812631a5cf5d3ed';
    /** The curve constant d = -121665/121666, little-endian. */
    private const D = 'a3785913ca4deb75abd841414d0a700098e879777940c78c73fe6f2bee6c0352';
    /** A square root of -1, little-endian. */
    private const SQRT_M1 = 'b0a00e4a271beec478e42fad0618432fa7d7fb3d99004d2b0bdfc14f8024832b';

    private function __construct() {}

    /** True only when `$signature` is a valid Ed25519 signature of `$message` under `$publicKey` (all raw bytes). */
    public static function verify(string $publicKey, string $message, string $signature): bool
    {
        return self::refusal($publicKey, $signature) === null
            && sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
    }

    /** The first check that the key or signature fails (one of the constants), or null when libsodium may be asked. */
    public static function refusal(string $publicKey, string $signature): ?string
    {
        if (strlen($signature) !== 64) {
            return self::SIGNATURE_LENGTH;
        }
        if (strlen($publicKey) !== 32) {
            return self::KEY_LENGTH;
        }
        $a = self::decode($publicKey);
        if ($a === null) {
            return self::KEY_ENCODING;
        }
        if (self::isSmallOrder($a[0], $a[1])) {
            return self::KEY_SMALL_ORDER;
        }
        if (self::decode(substr($signature, 0, 32)) === null) {
            return self::R_ENCODING;
        }
        if (strcmp(strrev(substr($signature, 32)), (string) hex2bin(self::L)) >= 0) {
            return self::S_RANGE;
        }
        return null;
    }

    /**
     * The affine point (x, y) that 32 bytes encode (RFC 8032, section 5.1.3), or null when they are not the canonical
     * encoding of a point on the curve.
     *
     * @return array{list<int>, list<int>}|null
     */
    private static function decode(string $enc): ?array
    {
        $sign = ord($enc[31]) >> 7;
        $enc[31] = chr(ord($enc[31]) & 0x7f);
        if (strcmp(strrev($enc), (string) hex2bin(self::P)) >= 0) {
            return null;
        }
        // x^2 = u/v with u = y^2 - 1 and v = d*y^2 + 1; the candidate root is u * v^3 * (u * v^7)^((p-5)/8).
        $y = self::limbs($enc);
        $one = self::limbs("\x01" . str_repeat("\x00", 31));
        $y2 = self::square($y);
        $u = self::subtract($y2, $one);
        $v = self::add(self::multiply(self::limbs((string) hex2bin(self::D)), $y2), $one);
        $v3 = self::multiply(self::square($v), $v);
        $v7 = self::multiply(self::square($v3), $v);
        $x = self::multiply(self::multiply($u, $v3), self::power22523(self::multiply($u, $v7)));
        $vx2 = self::multiply($v, self::square($x));
        if (!self::isZero(self::subtract($vx2, $u))) {
            if (!self::isZero(self::add($vx2, $u))) {
                return null;
            }
            $x = self::multiply($x, self::limbs((string) hex2bin(self::SQRT_M1)));
        }
        $xBytes = self::bytes($x);
        if ($xBytes === str_repeat("\x00", 32)) {
            return $sign === 1 ? null : [$x, $y];
        }
        if ((ord($xBytes[0]) & 1) !== $sign) {
            $x = self::subtract(self::limbs(str_repeat("\x00", 32)), $x);
        }
        return [$x, $y];
    }

    /**
     * True when the order of the point divides 8: three doublings give the identity (0, 1).
     *
     * @param list<int> $x
     * @param list<int> $y
     */
    private static function isSmallOrder(array $x, array $y): bool
    {
        $z = self::limbs("\x01" . str_repeat("\x00", 31));
        for ($i = 0; $i < 3; $i++) {
            // Projective doubling on -x^2 + y^2 = 1 + d*x^2*y^2; complete, so z is never zero.
            $xx = self::square($x);
            $yy = self::square($y);
            $zz = self::square($z);
            $h = self::add($xx, $yy);
            $e = self::subtract($h, self::square(self::add($x, $y)));
            $g = self::subtract($xx, $yy);
            $f = self::add(self::add($zz, $zz), $g);
            $x = self::multiply($e, $f);
            $y = self::multiply($g, $h);
            $z = self::multiply($f, $g);
        }
        return self::isZero($x) && self::isZero(self::subtract($y, $z));
    }

    // ── arithmetic modulo 2^255 - 19 ─────────────────────────────────────────────────────────────────────────────────

    /** @return list<int> */
    private static function limbs(string $littleEndian): array
    {
        return array_values((array) unpack('C32', $littleEndian));
    }

    /**
     * The canonical little-endian bytes (below p) of a field element.
     *
     * @param list<int> $a
     */
    private static function bytes(array $a): string
    {
        // Each pass moves everything above bit 255 back in as a multiple of 19, which leaves a value below 2^255.
        for ($pass = 0; $pass < 3; $pass++) {
            $a = self::carry($a);
            $top = $a[31] >> 7;
            $a[31] &= 0x7f;
            $a[0] += 19 * $top;
        }
        $a = self::carry($a);
        $out = pack('C*', ...$a);
        if (strcmp(strrev($out), (string) hex2bin(self::P)) >= 0) {
            // p <= value < 2^255, so the value minus p is the value plus 19 without bit 255.
            $a[0] += 19;
            $a = self::carry($a);
            $a[31] &= 0x7f;
            $out = pack('C*', ...$a);
        }
        return $out;
    }

    /** @param list<int> $a */
    private static function isZero(array $a): bool
    {
        return self::bytes($a) === str_repeat("\x00", 32);
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function add(array $a, array $b): array
    {
        for ($i = 0; $i < 32; $i++) {
            $a[$i] += $b[$i];
        }
        return $a;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function subtract(array $a, array $b): array
    {
        for ($i = 0; $i < 32; $i++) {
            $a[$i] -= $b[$i];
        }
        return $a;
    }

    /**
     * Bring every limb back to 8 bits; limb 0 can stay a few bits over. A limb may be negative (`>>` keeps the sign).
     *
     * @param list<int> $a
     * @return list<int>
     */
    private static function carry(array $a): array
    {
        for ($pass = 0; $pass < 2; $pass++) {
            $c = 0;
            for ($i = 0; $i < 32; $i++) {
                $c += $a[$i];
                $a[$i] = $c & 0xff;
                $c >>= 8;
            }
            $a[0] += 38 * $c; // 2^256 = 38 (mod p)
        }
        return $a;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function multiply(array $a, array $b): array
    {
        $out = [];
        for ($k = 0; $k < 32; $k++) {
            $low = 0;
            $high = 0;
            for ($i = 0; $i <= $k; $i++) {
                $low += $a[$i] * $b[$k - $i];
            }
            for (; $i < 32; $i++) {
                $high += $a[$i] * $b[$k + 32 - $i];
            }
            $out[] = $low + 38 * $high;
        }
        return self::carry($out);
    }

    /**
     * @param list<int> $a
     * @return list<int>
     */
    private static function square(array $a): array
    {
        $out = [];
        for ($k = 0; $k < 32; $k++) {
            $low = 0;
            $high = 0;
            for ($i = 0, $j = $k; $i < $j; $i++, $j--) {
                $low += $a[$i] * $a[$j];
            }
            for ($i = $k + 1, $j = 31; $i < $j; $i++, $j--) {
                $high += $a[$i] * $a[$j];
            }
            $sum = 2 * ($low + 38 * $high);
            if (($k & 1) === 0) {
                $m = $k >> 1;
                $sum += $a[$m] * $a[$m] + 38 * $a[$m + 16] * $a[$m + 16];
            }
            $out[] = $sum;
        }
        return self::carry($out);
    }

    /**
     * `$a` squared `$times` times.
     *
     * @param list<int> $a
     * @return list<int>
     */
    private static function squareTimes(array $a, int $times): array
    {
        while ($times-- > 0) {
            $a = self::square($a);
        }
        return $a;
    }

    /**
     * `$a` to the power (p-5)/8 = 2^252 - 3.
     *
     * @param list<int> $a
     * @return list<int>
     */
    private static function power22523(array $a): array
    {
        // $eN is a^(2^N - 1).
        $e2 = self::multiply(self::square($a), $a);
        $e4 = self::multiply(self::squareTimes($e2, 2), $e2);
        $e5 = self::multiply(self::square($e4), $a);
        $e10 = self::multiply(self::squareTimes($e5, 5), $e5);
        $e20 = self::multiply(self::squareTimes($e10, 10), $e10);
        $e40 = self::multiply(self::squareTimes($e20, 20), $e20);
        $e50 = self::multiply(self::squareTimes($e40, 10), $e10);
        $e100 = self::multiply(self::squareTimes($e50, 50), $e50);
        $e200 = self::multiply(self::squareTimes($e100, 100), $e100);
        $e250 = self::multiply(self::squareTimes($e200, 50), $e50);
        return self::multiply(self::squareTimes($e250, 2), $a);
    }
}
