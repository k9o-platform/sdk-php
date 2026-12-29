<?php

declare(strict_types=1);

namespace K9o;

/**
 * Scheduled triggers — $client->schedules. A schedule runs a function on a cron timetable.
 *
 *   list($status, $functionName, $limit, $cursor)  GET    /@<slug>/forge/schedules   (`$functionName` is sent as `function_name`)
 *   get($id)                                       GET    /@<slug>/forge/schedules/<id>
 *   create($input)                                 POST   /@<slug>/forge/schedules
 *   update($id, $patch)                            PATCH  /@<slug>/forge/schedules/<id>
 *   delete($id)                                    DELETE /@<slug>/forge/schedules/<id>        (204, no body)
 *   runs($id, $limit, $cursor)                     GET    /@<slug>/forge/schedules/<id>/runs
 *   runNow($id)                                    POST   /@<slug>/forge/schedules/<id>/run-now  (202)
 *
 * Lists are cursor-paginated, newest first: pass `$response->meta->cursor->next` of one page as `$cursor` of the next,
 * until it is null.
 *
 * A schedule interval under 5 minutes is rejected with 400 K9O_INVALID_FIELD_VALUE (field schedule_expression), on every plan.
 *
 * A bad argument throws KError K9O_INVALID_FIELD_VALUE before any request is sent.
 */
final class Schedules
{
    private const CATCHUP = ['skip', 'run_once', 'run_all'];
    private const CREATE_KEYS = ['functionName', 'scheduleExpression', 'scheduleTimezone', 'catchupPolicy', 'collection', 'enabled', 'logOkInvocations'];
    private const UPDATE_KEYS = ['scheduleExpression', 'scheduleTimezone', 'catchupPolicy', 'status', 'enabled', 'logOkInvocations'];

    /** SDK field => wire name. */
    private const WIRE = [
        'functionName' => 'function_name', 'scheduleExpression' => 'schedule_expression', 'scheduleTimezone' => 'schedule_timezone',
        'catchupPolicy' => 'catchup_policy', 'collection' => 'collection', 'status' => 'status', 'enabled' => 'enabled',
        'logOkInvocations' => 'log_ok_invocations',
    ];

    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(string $tail = ''): string
    {
        return UrlGrammar::projectPath(ApprovalChecks::projectSlug($this->config, 'schedules'), 'forge/schedules' . $tail);
    }

    private function one(mixed $id, string $tail = ''): string
    {
        return $this->path('/' . ApprovalChecks::id($id, 'schedule') . $tail);
    }

    /** @param array<string, mixed> $in */
    private static function checkFields(array $in, bool $create): void
    {
        $allowed = $create ? self::CREATE_KEYS : self::UPDATE_KEYS;
        foreach (array_keys($in) as $k) {
            if (!in_array($k, $allowed, true)) {
                throw ApprovalChecks::invalid(sprintf('unknown field "%s"; allowed: %s', (string) $k, implode(', ', $allowed)), ['field' => (string) $k]);
            }
        }
        foreach (['functionName', 'scheduleExpression', 'scheduleTimezone', 'collection'] as $k) {
            if (array_key_exists($k, $in) && (!is_string($in[$k]) || $in[$k] === '')) {
                throw ApprovalChecks::invalid("$k must be a non-empty string");
            }
        }
        if (array_key_exists('catchupPolicy', $in) && !in_array($in['catchupPolicy'], self::CATCHUP, true)) {
            throw ApprovalChecks::invalid('catchupPolicy must be one of skip, run_once, run_all');
        }
        if (array_key_exists('status', $in) && !in_array($in['status'], ['active', 'paused'], true)) {
            throw ApprovalChecks::invalid('status must be active or paused');
        }
        foreach (['enabled', 'logOkInvocations'] as $k) {
            if (array_key_exists($k, $in) && !is_bool($in[$k])) {
                throw ApprovalChecks::invalid("$k must be a boolean");
            }
        }
    }

    /**
     * Schedules, newest first, one page at a time.
     *
     * @param string|null $status       `active` or `paused`
     * @param string|null $functionName only the schedules of this function
     * @param mixed       $limit        1 to 200 (int); the gateway defaults to 50
     */
    public function list(?string $status = null, ?string $functionName = null, mixed $limit = null, ?string $cursor = null): Envelope
    {
        ApprovalChecks::limit($limit);
        if ($status !== null && !in_array($status, ['active', 'paused'], true)) {
            throw ApprovalChecks::invalid('status must be active or paused', ['status' => $status]);
        }
        $query = [];
        if ($status !== null) $query['status'] = $status;
        if ($functionName !== null) $query['function_name'] = $functionName;
        if ($limit !== null) $query['limit'] = (string) $limit;
        if ($cursor !== null) $query['cursor'] = $cursor;
        return HttpTransport::request($this->config, 'GET', $this->path(), null, $query);
    }

    public function get(mixed $id): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->one($id));
    }

    /**
     * Create a schedule; answers 201 with the schedule.
     *
     * @param array{functionName: string, scheduleExpression: string, scheduleTimezone?: string, catchupPolicy?: string, collection?: string, enabled?: bool, logOkInvocations?: bool} $input
     *        `functionName` is an existing function that is not retired. `scheduleExpression` is a five-field cron
     *        (minute 0-59, hour 0-23, day 1-31, month 1-12, weekday 0-6) or `@yearly`, `@annually`, `@monthly`,
     *        `@weekly`, `@daily`, `@midnight`, `@hourly`. `scheduleTimezone` is `UTC` (default) or `Region/City`.
     *        `catchupPolicy` is `skip` (default), `run_once` or `run_all`. `collection` is an existing collection,
     *        passed to the function with each run. `enabled` defaults to true; `logOkInvocations` to false.
     */
    public function create(array $input): Envelope
    {
        self::checkFields($input, true);
        foreach (['functionName', 'scheduleExpression'] as $k) {
            if (!array_key_exists($k, $input)) {
                throw ApprovalChecks::invalid("$k is required");
            }
        }
        return HttpTransport::request($this->config, 'POST', $this->path(), Options::wire($input, self::WIRE, 'schedules.create'));
    }

    /**
     * Change a schedule. Send at least one field; `status` `paused` stops it, `active` resumes it. The function cannot
     * be changed.
     *
     * @param array{scheduleExpression?: string, scheduleTimezone?: string, catchupPolicy?: string, status?: string, enabled?: bool, logOkInvocations?: bool} $patch
     */
    public function update(mixed $id, array $patch): Envelope
    {
        self::checkFields($patch, false);
        if ($patch === []) {
            throw ApprovalChecks::invalid('patch needs at least one of: ' . implode(', ', self::UPDATE_KEYS));
        }
        return HttpTransport::request($this->config, 'PATCH', $this->one($id), Options::wire($patch, self::WIRE, 'schedules.update'));
    }

    /** Delete a schedule. Answers 204 with no body, so `data` is null. */
    public function delete(mixed $id): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->one($id));
    }

    /**
     * The schedule's runs, newest first, one page at a time.
     *
     * @param mixed $limit 1 to 200 (int)
     */
    public function runs(mixed $id, mixed $limit = null, ?string $cursor = null): Envelope
    {
        ApprovalChecks::limit($limit);
        $path = $this->one($id, '/runs');
        $query = [];
        if ($limit !== null) $query['limit'] = (string) $limit;
        if ($cursor !== null) $query['cursor'] = $cursor;
        return HttpTransport::request($this->config, 'GET', $path, null, $query);
    }

    /** Start one run now, outside the timetable. Answers 202; `data` is whatever the gateway sent, as a raw array. */
    public function runNow(mixed $id): Envelope
    {
        return HttpTransport::request($this->config, 'POST', $this->one($id, '/run-now'));
    }
}
