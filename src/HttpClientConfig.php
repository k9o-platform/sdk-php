<?php

declare(strict_types=1);

namespace K9o;

/**
 * Per-instance HTTP config bound on K9oClient. Split out from
 * HttpTransport.php so Composer PSR-4 autoloading resolves it.
 */
final class HttpClientConfig
{
    /**
     * @param array<string, string> $defaultHeaders
     */
    public function __construct(
        public readonly string $baseUrl,
        public readonly ?string $apiKey = null,
        public readonly ?string $orgSlug = null,
        public readonly ?string $projectSlug = null,
        public readonly array $defaultHeaders = [],
        public readonly ?RetryConfig $retryConfig = null,
        /**
         * Optional transport override (tests): fn(string $method, string $url, list<string> $headerLines,
         * ?string $body): array{status:int, body:string, location:?string, error:string}. Default is ext-curl.
         * For slow extension calls it also answers `headers` (or `runId`, the `K9O-Run` header).
         * It must send exactly one request and return a 3xx answer as it is (with its `location`): the SDK follows
         * redirects itself under the redirect policy. A closure that follows on its own sends the request, headers
         * and body included, to the redirect target, and the SDK cannot see that it did.
         */
        public readonly ?\Closure $transport = null,
        /**
         * The `expectedKeyRefs` client option, already checked by `Crypto::checkExpectedKeyRefs`: a non-empty list of
         * key identifiers, or null when not set. Passed to the client crypto core on every call.
         *
         * @var list<string>|null
         */
        public readonly ?array $expectedKeyRefs = null,
        /**
         * The resolved plain-http opt-in (`K9O_ALLOW_INSECURE_HTTP` or the `allowInsecureHttp` client option; see
         * `InsecureHttp`). Only lets a redirect go http to http off loopback; the base URL was checked at construction.
         */
        public readonly bool $allowInsecureHttp = false
    ) {}
}
