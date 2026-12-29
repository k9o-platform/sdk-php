<?php

declare(strict_types=1);

namespace K9o;

/**
 * The step-up retry every fresh-proof route shares (`keys->rotate`, `authMigrations->uploadSecrets` and `rollback`).
 *
 * The first request carries no proof. On 401 `K9O_STEP_UP_REQUIRED` with a challenge, and a `stepUp` hook, the hook is
 * called with the challenge, the HTTP method and the URL, and the same request is sent once more with the
 * `x-k9o-step-up-proof` header. A refusal of the second request is thrown as it is. The proof is never logged and never put
 * in an error message.
 */
final class StepUp
{
    private function __construct() {}

    /**
     * With `$probe` true (a request that carries a body) and a hook, the challenge is asked for first with the same
     * request sent WITHOUT its body, because the gateway checks step-up before it reads the body; the real request then goes
     * out exactly once (with the proof when the probe answered a challenge, without otherwise), and never when the probe
     * answered that no step-up would do.
     *
     * @param callable(StepUpChallenge, string, string): array{method: string, proof: array<string, mixed>}|null $hook
     * @param string|null $operation named in the refusal of a malformed hook answer (never the answer itself)
     */
    public static function send(HttpClientConfig $config, string $method, string $path, mixed $body, ?callable $hook, ?string $operation = null, bool $probe = false): Envelope
    {
        if ($probe && $hook !== null) {
            $challenge = null;
            try {
                HttpTransport::request($config, $method, $path);
            } catch (KError $e) {
                if (StepUpChallenge::isUnsatisfiable($e)) {
                    throw $e;
                }
                $challenge = $e->status === 401 ? $e->stepUp() : null;
            }
            if ($challenge === null) {
                return HttpTransport::request($config, $method, $path, $body);
            }
            return HttpTransport::request($config, $method, $path, $body, [], ['x-k9o-step-up-proof' => self::proofHeader($config, $method, $path, $challenge, $hook, $operation)]);
        }
        try {
            return HttpTransport::request($config, $method, $path, $body);
        } catch (KError $e) {
            $challenge = $e->status === 401 ? $e->stepUp() : null;
            if ($hook === null || $challenge === null) {
                throw $e;
            }
            return HttpTransport::request($config, $method, $path, $body, [], ['x-k9o-step-up-proof' => self::proofHeader($config, $method, $path, $challenge, $hook, $operation)]);
        }
    }

    /**
     * Run the hook once and build the `x-k9o-step-up-proof` value: base64url (no padding) of
     * `{scope_set_root, nonce, method, proof}`. Also used by `kibo->vault->secrets->reveal`.
     *
     * @internal
     */
    public static function proofHeader(HttpClientConfig $config, string $method, string $path, StepUpChallenge $challenge, callable $hook, ?string $operation): string
    {
        $url = rtrim(Region::resolve($config), '/') . $path;
        $answer = $hook($challenge, $method, $url);
        $answeredMethod = is_array($answer) ? ($answer['method'] ?? null) : null;
        $proof = is_array($answer) ? ($answer['proof'] ?? null) : null;
        if (!is_string($answeredMethod) || $answeredMethod === '' || !is_array($proof) || $proof === [] || array_is_list($proof)
            || ($challenge->methods !== [] && !in_array($answeredMethod, $challenge->methods, true))) {
            throw DatasetChecks::invalid(
                ($operation !== null ? $operation . ': ' : '') . 'stepUp must return [\'method\' => one of the offered methods, \'proof\' => the proof as an object, e.g. [\'jws\' => ...] for dpop]',
                ['field' => 'stepUp', 'offered' => $challenge->methods]
            );
        }
        $json = json_encode(['scope_set_root' => $challenge->scopeSetRoot, 'nonce' => $challenge->nonce, 'method' => $answeredMethod, 'proof' => $proof], JSON_UNESCAPED_SLASHES);
        return rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
    }
}
