<?php

declare(strict_types=1);

namespace K9o;

/**
 * `$client->extensions->runs`: a run by its extension's slug and its id.
 *
 * The platform holds a request to an extension open for a limited time. Past it, the extension is not stopped: the call
 * goes on as a run, and the platform answers 202 with the run's id in its own `K9O-Run` header, which it removes from
 * every extension's answer. A 202 without that header is the extension's own answer and is returned as it is.
 *
 * A method waits for the run and then behaves as if the answer had come at once: it returns the extension's body, or
 * throws the error the extension answered with. The status is read from this client's own base URL, at a path built from
 * the run id; no address in an answer is ever followed, because the request carries the client's credential.
 *
 * The static methods are the SDK's own: the extension handles use them.
 */
final class ExtensionRuns
{
    /** The options of `$client->extensions->get($slug, $options)`. */
    public const CALL_OPTIONS = ['maxWaitMs', 'runAfterSec', 'onUpdate', 'idempotencyKey'];
    private const WAIT_OPTIONS = ['maxWaitMs', 'onUpdate'];
    private const STATES = ['queued', 'running', 'finished', 'failed', 'cancelled'];
    /** The most time between two reads of a run's status, and the time when the platform names none. */
    private const MAX_DELAY_MS = 10_000;
    private const FIRST_DELAY_MS = 2_000;
    /** The least, whatever the platform names: a wait of 0 must not turn into a tight loop. */
    private const MIN_DELAY_MS = 200;
    private const DEFAULT_MAX_WAIT_MS = 16 * 60_000;
    /** The request header a call's key goes in. */
    private const IDEMPOTENCY_HEADER = 'x-k9o-idempotency-key';
    /** A key as a header value: printable, no space, no longer than the platform keeps. */
    private const KEY = '/^[\x21-\x7e]{1,255}$/D';

    public function __construct(private readonly HttpClientConfig $config) {}

    /** Never the configuration: it holds the credential. */
    public function __debugInfo(): array
    {
        return [];
    }

    /** The run's status now. Only the credential that made the call, or a project admin, may read it. */
    public function get(string $slug, string $runId): ExtensionRun
    {
        $path = $this->where($slug, $runId);
        return self::read($runId, HttpTransport::single($this->config, 'GET', $path)->data)[0];
    }

    /**
     * Waits for the run, then returns what the method would have returned: the extension's body, or throws its error. For
     * a function's run that is the invoke envelope, as decoded JSON. Returns the ExtensionRun when it finished and its
     * answer was not kept.
     *
     * @param array{maxWaitMs?: int|float, onUpdate?: callable(ExtensionRun): void} $options
     */
    public function wait(string $slug, string $runId, array $options = []): mixed
    {
        Options::check($options, self::WAIT_OPTIONS, 'extensions->runs->wait');
        $path = $this->where($slug, $runId);
        [$run, $answer] = self::waitFor($this->config, $slug, $runId, $path, null, true, $options);
        return $answer === null ? $run : HttpTransport::passthroughAnswer($answer, rtrim($this->config->baseUrl, '/') . $path);
    }

    /** Asks the platform to stop the run. What it has written stays written. Returns the run as it is after that. */
    public function cancel(string $slug, string $runId): ExtensionRun
    {
        $path = $this->where($slug, $runId);
        return self::read($runId, HttpTransport::single($this->config, 'POST', $path . '/cancel', new \stdClass())->data)[0];
    }

    /** The run's path, once the project, the slug and the run id are each safe to put in it. */
    private function where(string $slug, string $runId): string
    {
        $project = Vault::requireProjectSlug($this->config, 'extensions');
        if (preg_match(ExtensionTransport::SLUG, $project) !== 1) {
            throw self::invalid('projectSlug', "the client's projectSlug must be lower-case letters, digits and hyphens");
        }
        if (preg_match(ExtensionTransport::SLUG, $slug) !== 1) {
            throw self::invalid('slug', 'the extension slug must be lower-case letters, digits and hyphens');
        }
        if (preg_match(HttpTransport::RUN_ID, $runId) !== 1) {
            throw self::invalid('runId', 'the run id must be the id a run was given');
        }
        return self::path($project, $slug, $runId);
    }

    /** @param array<string, mixed> $context */
    private static function invalid(string $field, string $message, array $context = []): KError
    {
        return new KError('K9O_INVALID_FIELD_VALUE', $message, ['field' => $field] + $context);
    }

    private static function path(string $project, string $slug, string $runId): string
    {
        return UrlGrammar::projectPath($project, 'extensions/' . $slug . '/runs/' . $runId);
    }

    /** @internal The key for one call: the caller's, or a fresh random one. */
    public static function idempotencyKey(mixed $given): string
    {
        if ($given === null) {
            return bin2hex(random_bytes(16));
        }
        if (!is_string($given) || preg_match(self::KEY, $given) !== 1) {
            throw self::invalid('idempotencyKey', 'idempotencyKey must be 1 to 255 printable characters with no space');
        }
        return $given;
    }

    /**
     * @internal The headers of one call: its key when it may write, and how long the platform should wait.
     *
     * @return array<string, string>
     */
    public static function callHeaders(?string $key, mixed $runAfterSec): array
    {
        $headers = $key === null ? [] : [self::IDEMPOTENCY_HEADER => $key];
        if ($runAfterSec === null) {
            return $headers;
        }
        if (!is_int($runAfterSec) || $runAfterSec < 1 || $runAfterSec > 30) {
            throw self::invalid('runAfterSec', 'runAfterSec must be a whole number of seconds from 1 to 30');
        }
        return $headers + ['prefer' => 'wait=' . $runAfterSec];
    }

    /**
     * @internal When the answer to a call was lost, its error carries the call's key: sent again with it, the call does
     * not run twice.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    public static function keyed(?string $key, \Closure $call): mixed
    {
        try {
            return $call();
        } catch (KError $e) {
            if ($key !== null && $e->code === 'K9O_UPSTREAM_UNAVAILABLE' && $e->status === null) {
                $e->context['idempotencyKey'] = $key;
            }
            throw $e;
        }
    }

    /**
     * @internal Waits for the run a route call became. A finished run is read by the same code as a direct answer.
     *
     * @param array<string, mixed> $options
     */
    public static function followRoute(HttpClientConfig $config, string $project, string $slug, PlatformRun $moved, array $options): mixed
    {
        [$run, $answer] = self::follow($config, $project, $slug, $moved, $options);
        return $answer === null ? $run : HttpTransport::passthroughAnswer($answer, $moved->url);
    }

    /**
     * @internal Waits for the run a function call became.
     *
     * @param array<string, mixed> $options
     */
    public static function followFunction(HttpClientConfig $config, string $project, string $slug, PlatformRun $moved, array $options): Envelope
    {
        [$run, $answer] = self::follow($config, $project, $slug, $moved, $options);
        return $answer === null ? new Envelope($run, new Meta()) : HttpTransport::envelopeAnswer($answer, $moved->url);
    }

    /** @return array{ExtensionRun, ?array} */
    private static function follow(HttpClientConfig $config, string $project, string $slug, PlatformRun $moved, array $options): array
    {
        if (isset($options['onUpdate'])) {
            $options['onUpdate'](new ExtensionRun($moved->runId, ['state' => 'running']));
        }
        return self::waitFor($config, $slug, $moved->runId, self::path($project, $slug, $moved->runId), $moved->retryAfterSec, false, $options);
    }

    /**
     * The run in a status answer, and the answer it finished with (null while it goes on, or when none was kept).
     *
     * @return array{ExtensionRun, ?array{status: int, body: string, contentType: ?string}}
     */
    private static function read(string $runId, mixed $data): array
    {
        $unreadable = static fn (string $message): KError => new KError('K9O_INTERNAL_ERROR', $message, ['runId' => $runId]);
        if (!is_array($data) || !in_array($data['state'] ?? null, self::STATES, true)
            || (array_key_exists('run_id', $data) && $data['run_id'] !== $runId)) {
            throw $unreadable('The status of the run is not one this version can read');
        }
        $run = new ExtensionRun($runId, $data);
        if ($run->state !== 'finished') {
            return [$run, null];
        }
        if ($run->httpStatus === null || $run->httpStatus < 200 || $run->httpStatus > 599) {
            throw $unreadable('The run finished with no status this version can read');
        }
        if (!$run->resultStored) {
            return [$run, null];
        }
        $body = base64_decode($data['result']['body'], true);
        if ($body === false) {
            throw $unreadable('The answer the run finished with is not base64');
        }
        $type = $data['result']['content_type'] ?? null;
        return [$run, [
            'status' => $run->httpStatus,
            'body' => in_array($run->httpStatus, [204, 205, 304], true) ? '' : $body,
            'contentType' => is_string($type) ? $type : null,
        ]];
    }

    private static function mayPass(KError $e): bool
    {
        return in_array($e->status, [429, 502, 503, 504], true) || ($e->status === null && $e->code === 'K9O_UPSTREAM_UNAVAILABLE');
    }

    /**
     * Waits for a run to end.
     *
     * @param array<string, mixed> $options
     * @return array{ExtensionRun, ?array}
     */
    private static function waitFor(
        HttpClientConfig $config,
        string $slug,
        string $runId,
        string $path,
        ?int $retryAfterSec,
        bool $readNow,
        array $options
    ): array {
        $max = $options['maxWaitMs'] ?? self::DEFAULT_MAX_WAIT_MS;
        if ((!is_int($max) && !is_float($max)) || !($max >= 0)) {
            throw self::invalid('maxWaitMs', 'maxWaitMs must be a number of milliseconds, 0 or more', ['runId' => $runId]);
        }
        $until = hrtime(true) / 1e6 + $max;
        $step = self::FIRST_DELAY_MS;
        $asked = $retryAfterSec;
        $atOnce = $readNow;
        $last = false;
        $lastError = null;
        while (true) {
            $left = $until - hrtime(true) / 1e6;
            if (!$atOnce && ($last || $left <= 0)) {
                throw new KError(
                    'K9O_EXTENSION_RUN_PENDING',
                    'The call is still running',
                    ['runId' => $runId, 'slug' => $slug] + ($lastError === null ? [] : ['lastError' => $lastError]),
                    sprintf('Wait for it with extensions->runs->wait("%s", "%s"). Calling the method again would start another run.', $slug, $runId)
                );
            }
            if (!$atOnce) {
                $wanted = max(self::MIN_DELAY_MS, $asked !== null ? $asked * 1000 : $step);
                // The last read is at the end of the wait, not one delay before it.
                $last = $wanted >= $left;
                usleep((int) ceil(min($left, $wanted) * 1000));
            }
            $atOnce = false;
            $step = min($step * 1.5, self::MAX_DELAY_MS);
            $asked = null;
            try {
                [$run, $answer] = self::read($runId, HttpTransport::single($config, 'GET', $path)->data);
            } catch (KError $e) {
                if (!self::mayPass($e)) {
                    $e->context['runId'] ??= $runId;
                    throw $e;
                }
                $asked = $e->retryAfterSec;
                $lastError = $e->code;
                continue;
            }
            $lastError = null;
            if (isset($options['onUpdate'])) {
                $options['onUpdate']($run);
            }
            if (self::ended($run, $answer)) {
                return [$run, $answer];
            }
        }
    }

    /** True when the run has ended with an answer, or with none kept. Throws when it ended badly. */
    private static function ended(ExtensionRun $run, ?array $answer): bool
    {
        switch ($run->state) {
            case 'queued':
            case 'running':
                return false;
            case 'failed':
                throw new KError('K9O_EXTENSION_RUN_FAILED', 'The extension did not finish the call', [
                    'runId' => $run->runId,
                    'reason' => $run->reason,
                    'functionCode' => $run->functionCode,
                    'functionMessage' => $run->functionMessage,
                ]);
            case 'cancelled':
                throw new KError('K9O_EXTENSION_RUN_CANCELLED', 'The call was cancelled', ['runId' => $run->runId]);
        }
        if ($answer === null && $run->httpStatus >= 300) {
            throw new KError(
                'K9O_INTERNAL_ERROR',
                sprintf('The extension answered %d; the platform keeps no copy of the answer for this project', $run->httpStatus),
                ['runId' => $run->runId, 'status' => $run->httpStatus],
                null,
                $run->httpStatus
            );
        }
        return true;
    }
}
