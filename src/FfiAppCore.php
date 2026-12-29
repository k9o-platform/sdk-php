<?php

declare(strict_types=1);

namespace K9o;

/**
 * The Kibo core, loaded from its native library through PHP's FFI extension: an `AppCore` for `KiboClientCore`.
 *
 * The library (`libkibo_kms_rest_ffi.so`, `.dylib` or `kibo_kms_rest_ffi.dll`, zk-bundle-v2.17.0 or later) exports
 * uniffi functions, which take and return length-prefixed byte buffers rather than plain C structs. This class writes
 * and reads that byte layout (big-endian integers, 32-bit length prefixes, 1-based enum tags) for the four functions
 * `KiboClientCore` uses, and nothing else. The cryptography and the calls to your cloud stay entirely in the core.
 *
 * It needs `ext-ffi` with FFI enabled (`ffi.enable=true`, or `preload` for the command line). The class loads without
 * the extension or the library; they are needed only when you construct it, which throws `KError`
 * `KIBO_WASM_ERROR` with the missing piece named.
 *
 * Calls block until the core returns. The core ends the exchange with your cloud on its own request timeouts; the
 * `timeoutMs` option is not passed to it, so `KiboClientCore` treats a call that returns after its deadline as
 * `KIBO_EXCHANGE_TIMEOUT`.
 */
final class FfiAppCore implements AppCore
{
    /** The uniffi contract version the layout below was written for (the version the generated bindings check). */
    private const CONTRACT_VERSION = 26;

    private const CDEF = <<<'C'
        typedef struct RustBuffer { uint64_t capacity; uint64_t len; uint8_t *data; } RustBuffer;
        typedef struct ForeignBytes { int32_t len; const uint8_t *data; } ForeignBytes;
        typedef struct RustCallStatus { int8_t code; RustBuffer error_buf; } RustCallStatus;
        uint32_t ffi_kibo_kms_rest_ffi_uniffi_contract_version(void);
        RustBuffer ffi_kibo_kms_rest_ffi_rustbuffer_from_bytes(ForeignBytes bytes, RustCallStatus *out_status);
        void ffi_kibo_kms_rest_ffi_rustbuffer_free(RustBuffer buf, RustCallStatus *out_status);
        RustBuffer uniffi_kibo_kms_rest_ffi_fn_func_acquire_kms_credential_blocking(RustBuffer input, RustCallStatus *out_status);
        RustBuffer uniffi_kibo_kms_rest_ffi_fn_func_app_crypto_open_blocking(RustBuffer input, RustCallStatus *out_status);
        RustBuffer uniffi_kibo_kms_rest_ffi_fn_func_app_crypto_seal_blocking(RustBuffer input, RustCallStatus *out_status);
        RustBuffer uniffi_kibo_kms_rest_ffi_fn_func_core_capabilities(RustCallStatus *out_status);
        C;

    private const PROVIDERS = ['aws-kms' => 1, 'gcp-kms' => 2, 'azure-kv' => 3, 'hashicorp-vault' => 4];
    private const POSTURES = ['byok' => 1, 'hyok' => 2];

    /**
     * One loaded handle per library file, kept for the life of the process. The core runs its own threads and keeps
     * process-wide state; letting PHP unload the library when an adapter is released would pull that out from under
     * it and corrupt the next call.
     *
     * @var array<string, \FFI>
     */
    private static array $loaded = [];

    private \FFI $ffi;

    /**
     * @param string $libraryPath Full path of the core's native library.
     * @throws KError KIBO_WASM_ERROR when `ext-ffi` is missing or disabled, the library cannot be loaded, or it is not
     *   the contract this class was written for.
     */
    public function __construct(string $libraryPath)
    {
        if (!class_exists(\FFI::class)) {
            throw self::fail('PHP FFI is not available: enable ext-ffi (and ffi.enable=true outside the command line)');
        }
        if (!is_file($libraryPath)) {
            throw self::fail('the Kibo core library was not found at the path given');
        }
        try {
            $key = realpath($libraryPath) ?: $libraryPath;
            $this->ffi = self::$loaded[$key] ??= \FFI::cdef(self::CDEF, $libraryPath);
            $version = $this->ffi->ffi_kibo_kms_rest_ffi_uniffi_contract_version();
        } catch (\Throwable $e) {
            $old = str_contains($e->getMessage(), 'GLIBC_')
                ? " (this system's C library, glibc, is older than the library needs; see Requirements in the README)" : '';
            throw self::fail('the Kibo core library could not be loaded: ' . $e->getMessage() . $old);
        }
        if ($version !== self::CONTRACT_VERSION) {
            throw self::fail(sprintf('the Kibo core library speaks uniffi contract %d; this adapter needs %d (zk-bundle-v2.17.0)', $version, self::CONTRACT_VERSION));
        }
    }

    public function coreCapabilities(): array
    {
        $r = new UniffiReader($this->call('uniffi_kibo_kms_rest_ffi_fn_func_core_capabilities', null));
        $out = $r->strings();
        $r->done();
        return $out;
    }

    public function acquireKmsCredential(array $input, array $options = []): array
    {
        $w = new UniffiWriter();
        $spec = $input['spec'] ?? null;
        if (!is_array($spec)) {
            throw self::decode('spec must be an array');
        }
        $this->writeSpec($w, $spec);
        $w->str(self::str($input, 'identity_token'));
        $w->u64(self::int($input, 'now_unix_secs'));
        $r = new UniffiReader($this->call('uniffi_kibo_kms_rest_ffi_fn_func_acquire_kms_credential_blocking', $w->bytes()));
        $out = ['secret' => $r->str(), 'expires_at_unix_secs' => $r->u64()];
        $r->done();
        return $out;
    }

    public function appCryptoSeal(array $input): array
    {
        $w = new UniffiWriter();
        $w->i32(self::tag(self::PROVIDERS, self::str($input, 'provider'), 'provider'));
        $w->i32(self::tag(self::POSTURES, self::str($input, 'posture'), 'posture'));
        $this->writeCred($w, $input);
        $ref = $input['key_ref'] ?? null;
        if (!is_array($ref)) {
            throw self::decode('key_ref must be an array');
        }
        $w->u64(self::int($ref, 'version'));
        $w->str(self::str($ref, 'external_ref'));
        $this->writeProviderConfig($w, $input);
        $w->str(self::str($input, 'project_id'));
        $w->str(self::str($input, 'crypt'));
        $w->optStr(self::optStr($input, 'context'));
        $w->bytesField(self::str($input, 'plaintext'));
        $w->strings(self::strings($input, 'expected_key_refs'));
        $r = new UniffiReader($this->call('uniffi_kibo_kms_rest_ffi_fn_func_app_crypto_seal_blocking', $w->bytes()));
        $out = ['container' => $r->bytesField()];
        $r->done();
        return $out;
    }

    public function appCryptoOpen(array $input): array
    {
        $w = new UniffiWriter();
        $this->writeCred($w, $input);
        $this->writeProviderConfig($w, $input);
        $w->str(self::str($input, 'project_id'));
        $w->str(self::str($input, 'crypt'));
        $w->optStr(self::optStr($input, 'context'));
        $w->bytesField(self::str($input, 'container'));
        $w->strings(self::strings($input, 'expected_key_refs'));
        $r = new UniffiReader($this->call('uniffi_kibo_kms_rest_ffi_fn_func_app_crypto_open_blocking', $w->bytes()));
        $out = ['plaintext' => $r->bytesField()];
        $r->done();
        return $out;
    }

    /** @param array<string, mixed> $spec */
    private function writeSpec(UniffiWriter $w, array $spec): void
    {
        switch ($spec['provider'] ?? null) {
            case 'aws':
                $w->i32(1);
                $w->str(self::str($spec, 'role_arn'));
                $w->str(self::str($spec, 'session_name'));
                $w->str(self::str($spec, 'region'));
                $w->str(self::str($spec, 'key_arn'));
                $w->u32(self::int($spec, 'duration_secs'));
                return;
            case 'gcp':
                $w->i32(2);
                $w->str(self::str($spec, 'audience'));
                return;
            case 'azure':
                $w->i32(3);
                $w->str(self::str($spec, 'tenant_id'));
                $w->str(self::str($spec, 'client_id'));
                $w->str(self::str($spec, 'scope'));
                return;
            case 'vault':
                $w->i32(4);
                $w->str(self::str($spec, 'vault_addr'));
                $w->str(self::str($spec, 'jwt_auth_mount')); // the core's own field is named `mount`
                $w->str(self::str($spec, 'role'));
                return;
        }
        throw self::decode('spec.provider must be "aws", "gcp", "azure" or "vault"');
    }

    /** @param array<string, mixed> $input */
    private function writeCred(UniffiWriter $w, array $input): void
    {
        $c = $input['kms_credential'] ?? null;
        if (!is_array($c)) {
            throw self::decode('kms_credential must be an array');
        }
        $w->str(self::str($c, 'secret'));
        $w->u64(self::int($c, 'expires_at_unix_secs'));
    }

    /** @param array<string, mixed> $input */
    private function writeProviderConfig(UniffiWriter $w, array $input): void
    {
        $c = $input['provider_config'] ?? null;
        if (!is_array($c)) {
            throw self::decode('provider_config must be an array');
        }
        $w->optStr(self::optStr($c, 'aws_region'));
        $w->optStr(self::optStr($c, 'vault_address'));
        // Optional list: Vault node origins a redirect may be followed to.
        if (($c['vault_redirect_allow_origins'] ?? null) === null) {
            $w->none();
        } else {
            $w->some();
            $w->strings(self::strings($c, 'vault_redirect_allow_origins'));
        }
    }

    /**
     * Calls one exported function: the argument bytes (null for none) go in as a RustBuffer, the answer bytes come out.
     *
     * @return string The answer bytes.
     * @throws \RuntimeException "<CODE>: <detail>" when the core refuses.
     */
    private function call(string $fn, ?string $arg): string
    {
        $ffi = $this->ffi;
        $status = $ffi->new('RustCallStatus');
        if ($arg === null) {
            $out = $ffi->$fn(\FFI::addr($status));
        } else {
            $n = strlen($arg);
            $mem = $ffi->new('uint8_t[' . max($n, 1) . ']');
            if ($n > 0) {
                \FFI::memcpy($mem, $arg, $n);
            }
            $fb = $ffi->new('ForeignBytes');
            $fb->len = $n;
            $fb->data = $ffi->cast('uint8_t*', $mem);
            $st = $ffi->new('RustCallStatus');
            $in = $ffi->ffi_kibo_kms_rest_ffi_rustbuffer_from_bytes($fb, \FFI::addr($st));
            $out = $ffi->$fn($in, \FFI::addr($status));
        }
        if ($status->code === 0) {
            return $this->take($out);
        }
        if ($status->code === 1) {
            throw $this->liftError($this->take($status->error_buf));
        }
        $msg = $status->error_buf->len > 0 ? $this->take($status->error_buf) : 'unknown panic in the core';
        throw new \RuntimeException('KIBO_WASM_ERROR: the core stopped unexpectedly: ' . $msg);
    }

    /** Copies a RustBuffer's bytes out and gives the buffer back to the core. */
    private function take(\FFI\CData $buf): string
    {
        $bytes = $buf->len > 0 ? \FFI::string($buf->data, (int) $buf->len) : '';
        $st = $this->ffi->new('RustCallStatus');
        $this->ffi->ffi_kibo_kms_rest_ffi_rustbuffer_free($buf, \FFI::addr($st));
        return $bytes;
    }

    /** `ZkFfiUniffiError`: 1 Platform(code, detail), 2 UpstreamKms(detail), 3 PostureViolation(code, detail, ...). */
    private function liftError(string $bytes): \RuntimeException
    {
        try {
            $r = new UniffiReader($bytes);
            $variant = $r->i32();
            if ($variant === 1 || $variant === 3) {
                $code = $r->str();
                $detail = $r->str();
                return new \RuntimeException($code . ': ' . $detail);
            }
            if ($variant === 2) {
                return new \RuntimeException('UPSTREAM_KMS_ERROR: ' . $r->str());
            }
        } catch (\Throwable) {
            // fall through to the generic answer
        }
        return new \RuntimeException('KIBO_WASM_ERROR: the core returned an error this adapter cannot read');
    }

    /** @param array<string, mixed> $a */
    private static function str(array $a, string $k): string
    {
        if (!isset($a[$k]) || !is_string($a[$k])) {
            throw self::decode("$k must be a string");
        }
        return $a[$k];
    }

    /** @param array<string, mixed> $a */
    private static function optStr(array $a, string $k): ?string
    {
        if (!array_key_exists($k, $a) || $a[$k] === null) {
            return null;
        }
        return self::str($a, $k);
    }

    /** @param array<string, mixed> $a */
    private static function int(array $a, string $k): int
    {
        if (!isset($a[$k]) || !is_int($a[$k]) || $a[$k] < 0) {
            throw self::decode("$k must be a non-negative integer");
        }
        return $a[$k];
    }

    /**
     * @param array<string, mixed> $a
     * @return list<string>
     */
    private static function strings(array $a, string $k): array
    {
        $v = $a[$k] ?? null;
        if (!is_array($v)) {
            throw self::decode("$k must be a list of strings");
        }
        foreach ($v as $s) {
            if (!is_string($s)) {
                throw self::decode("$k must be a list of strings");
            }
        }
        return array_values($v);
    }

    /** @param array<string, int> $map */
    private static function tag(array $map, string $v, string $field): int
    {
        if (!isset($map[$v])) {
            throw self::decode("$field has a value the core does not know");
        }
        return $map[$v];
    }

    private static function fail(string $message): KError
    {
        return new KError('KIBO_WASM_ERROR', $message);
    }

    private static function decode(string $message): KError
    {
        return new KError('KIBO_WASM_DECODE_ERROR', $message);
    }
}

/** @internal Builds a uniffi byte buffer: big-endian integers, i32 length prefixes. */
final class UniffiWriter
{
    private string $b = '';

    public function bytes(): string
    {
        return $this->b;
    }

    public function i32(int $v): void
    {
        $this->b .= pack('N', $v & 0xFFFFFFFF);
    }

    public function u32(int $v): void
    {
        if ($v > 0xFFFFFFFF) {
            throw new KError('KIBO_WASM_DECODE_ERROR', 'a number is too large for the core');
        }
        $this->b .= pack('N', $v);
    }

    public function u64(int $v): void
    {
        $this->b .= pack('J', $v);
    }

    public function str(string $v): void
    {
        $this->i32(strlen($v));
        $this->b .= $v;
    }

    public function bytesField(string $v): void
    {
        $this->str($v);
    }

    public function optStr(?string $v): void
    {
        if ($v === null) {
            $this->b .= "\x00";
            return;
        }
        $this->b .= "\x01";
        $this->str($v);
    }

    public function none(): void
    {
        $this->b .= "\x00";
    }

    public function some(): void
    {
        $this->b .= "\x01";
    }

    /** @param list<string> $v */
    public function strings(array $v): void
    {
        $this->i32(count($v));
        foreach ($v as $s) {
            $this->str($s);
        }
    }
}

/** @internal Reads a uniffi byte buffer; every read is bounds-checked. */
final class UniffiReader
{
    private int $o = 0;

    public function __construct(private readonly string $b)
    {
    }

    private function take(int $n): string
    {
        if ($n < 0 || $this->o + $n > strlen($this->b)) {
            throw new KError('KIBO_WASM_DECODE_ERROR', 'the core returned a shorter answer than its layout promises');
        }
        $s = substr($this->b, $this->o, $n);
        $this->o += $n;
        return $s;
    }

    public function i32(): int
    {
        $v = unpack('N', $this->take(4))[1];
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    public function u64(): int
    {
        return unpack('J', $this->take(8))[1];
    }

    public function str(): string
    {
        return $this->take($this->i32());
    }

    public function bytesField(): string
    {
        return $this->str();
    }

    /** @return list<string> */
    public function strings(): array
    {
        $n = $this->i32();
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->str();
        }
        return $out;
    }

    public function done(): void
    {
        if ($this->o !== strlen($this->b)) {
            throw new KError('KIBO_WASM_DECODE_ERROR', 'the core returned more bytes than its layout promises');
        }
    }
}
