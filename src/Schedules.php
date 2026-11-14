<?php

declare(strict_types=1);

namespace K9o;

/**
 * Scheduled triggers — $client->schedules. A schedule runs a function on a cron timetable.
 *
 *   list($status, $function_name, $limit, $cursor)  GET    /@<slug>/forge/schedules   (`$function_name` is sent as `function_name`)
 *   get($id)                                       GET    /@<slug>/forge/schedules/<id>
 *   create($input)                                 POST   /@<slug>/forge/schedules
 *   update($id, $patch)                            PATCH  /@<slug>/forge/schedules/<id>
 *   delete($id)                                    DELETE /@<slug>/forge/schedules/<id>        (204, no body)
 *   runs($id, $limit, $cursor)                     GET    /@<slug>/forge/schedules/<id>/runs
 *   run_now($id)                                    POST   /@<slug>/forge/schedules/<id>/run-now  (202)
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
    private const CREATE_KEYS = ['function_name', 'schedule_expression', 'schedule_timezone', 'catchup_policy', 'collection', 'enabled', 'log_ok_invocations'];
    private const UPDATE_KEYS = ['schedule_expression', 'schedule_timezone', 'catchup_policy', 'status', 'enabled', 'log_ok_invocations'];

    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(string $tail = ''): string
    {
        return UrlGrammar::project_path(ApprovalChecks::project_slug($this->config, 'schedules'), 'forge/schedules' . $tail);
    }

    private function one(mixed $id, string $tail = ''): string
    {
        return $this->path('/' . ApprovalChecks::id($id, 'schedule') . $tail);
    }

    /**
     * The request body with the camelCase keys the gateway reads.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function wire(array $in): array
    {
        $map = ['function_name' => 'functionName', 'schedule_expression' => 'scheduleExpression', 'schedule_timezone' => 'scheduleTimezone', 'catchup_policy' => 'catchupPolicy', 'log_ok_invocations' => 'logOkInvocations'];
        $out = [];
        foreach ($in as $k => $v) {
            $out[$map[$k] ?? $k] = $v;
        }
        return $out;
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
        foreach (['function_name', 'schedule_expression', 'schedule_timezone', 'collection'] as $k) {
            if (array_key_exists($k, $in) && (!is_string($in[$k]) || $in[$k] === '')) {
                throw ApprovalChecks::invalid("$k must be a non-empty string");
            }
        }
        if (array_key_exists('catchup_policy', $in) && !in_array($in['catchup_policy'], self::CATCHUP, true)) {
            throw ApprovalChecks::invalid('catchup_policy must be one of skip, run_once, run_all');
        }
        if (array_key_exists('status', $in) && !in_array($in['status'], ['active', 'paused'], true)) {
            throw ApprovalChecks::invalid('status must be active or paused');
        }
        foreach (['enabled', 'log_ok_invocations'] as $k) {
            if (array_key_exists($k, $in) && !is_bool($in[$k])) {
                throw ApprovalChecks::invalid("$k must be a boolean");
            }
        }
    }

    /**
     * Schedules, newest first, one page at a time.
     *
     * @param string|null $status       `active` or `paused`
     * @param string|null $function_name only the schedules of this function
     * @param mixed       $limit        1 to 200 (int); the gateway defaults to 50
     */
    public function list(?string $status = null, ?string $function_name = null, mixed $limit = null, ?string $cursor = null): Envelope
    {
        ApprovalChecks::limit($limit);
        if ($status !== null && !in_array($status, ['active', 'paused'], true)) {
            throw ApprovalChecks::invalid('status must be active or paused', ['status' => $status]);
        }
        $query = [];
        if ($status !== null) $query['status'] = $status;
        if ($function_name !== null) $query['function_name'] = $function_name;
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
     * @param array{function_name: string, schedule_expression: string, schedule_timezone?: string, catchup_policy?: string, collection?: string, enabled?: bool, log_ok_invocations?: bool} $input
     *        `function_name` is an existing function that is not retired. `schedule_expression` is a five-field cron
     *        (minute 0-59, hour 0-23, day 1-31, month 1-12, weekday 0-6) or `@yearly`, `@annually`, `@monthly`,
     *        `@weekly`, `@daily`, `@midnight`, `@hourly`. `schedule_timezone` is `UTC` (default) or `Region/City`.
     *        `catchup_policy` is `skip` (default), `run_once` or `run_all`. `collection` is an existing collection,
     *        passed to the function with each run. `enabled` defaults to true; `log_ok_invocations` to false.
     */
    public function create(array $input): Envelope
    {
        self::checkFields($input, true);
        foreach (['function_name', 'schedule_expression'] as $k) {
            if (!array_key_exists($k, $input)) {
                throw ApprovalChecks::invalid("$k is required");
            }
        }
        return HttpTransport::request($this->config, 'POST', $this->path(), self::wire($input));
    }

    /**
     * Change a schedule. Send at least one field; `status` `paused` stops it, `active` resumes it. The function cannot
     * be changed.
     *
     * @param array{schedule_expression?: string, schedule_timezone?: string, catchup_policy?: string, status?: string, enabled?: bool, log_ok_invocations?: bool} $patch
     */
    public function update(mixed $id, array $patch): Envelope
    {
        self::checkFields($patch, false);
        if ($patch === []) {
            throw ApprovalChecks::invalid('patch needs at least one of: ' . implode(', ', self::UPDATE_KEYS));
        }
        return HttpTransport::request($this->config, 'PATCH', $this->one($id), self::wire($patch));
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
    public function run_now(mixed $id): Envelope
    {
        return HttpTransport::request($this->config, 'POST', $this->one($id, '/run-now'));
    }
}
