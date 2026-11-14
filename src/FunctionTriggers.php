<?php

declare(strict_types=1);

namespace K9o;

/**
 * Event triggers — $client->functions->triggers. Run a function when a record is inserted, updated, deleted or
 * upserted in a collection. Needs the project admin role. For triggers on a timetable see `$client->schedules`.
 *
 *   list($name)                         GET    /@<slug>/functions/<name>/triggers
 *   create($name, $input)               POST   /@<slug>/functions/<name>/triggers
 *   update($name, $trigger_id, $patch)  PATCH  /@<slug>/functions/<name>/triggers/<trigger_id>
 *   delete($name, $trigger_id)           DELETE /@<slug>/functions/<name>/triggers/<trigger_id>   (204, no body)
 *
 * A bad argument throws KError K9O_INVALID_FIELD_VALUE before any request is sent.
 */
final class FunctionTriggers
{
    private const EVENTS = ['insert', 'update', 'delete', 'upsert'];
    private const CREATE_KEYS = ['collection', 'events', 'filter', 'enabled', 'log_ok_invocations'];
    private const UPDATE_KEYS = ['events', 'filter', 'enabled', 'log_ok_invocations'];

    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(mixed $name, string $tail = ''): string
    {
        $slug = ApprovalChecks::project_slug($this->config, 'functions');
        return UrlGrammar::project_path($slug, 'functions/' . ApprovalChecks::id($name, 'function name') . '/triggers' . $tail);
    }

    private static function checkEvents(mixed $events): void
    {
        $ok = is_array($events) && array_is_list($events) && count($events) >= 1 && count($events) <= 4;
        if ($ok) {
            foreach ($events as $e) {
                if (!is_string($e) || !in_array($e, self::EVENTS, true)) {
                    $ok = false;
                }
            }
        }
        if (!$ok) {
            throw ApprovalChecks::invalid('events must list 1 to 4 of insert, update, delete, upsert', ['events' => $events]);
        }
    }

    private static function checkFlag(array $in, string $key): void
    {
        if (array_key_exists($key, $in) && !is_bool($in[$key])) {
            throw ApprovalChecks::invalid("$key must be a boolean");
        }
    }

    private static function checkFilter(array $in): void
    {
        if (array_key_exists('filter', $in) && $in['filter'] !== null && !($in['filter'] instanceof \stdClass) && !is_array($in['filter'])) {
            throw ApprovalChecks::invalid('filter must be a predicate object or null');
        }
    }

    /**
     * The request body: `log_ok_invocations` is sent as the camelCase key the gateway reads.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function wire(array $in): array
    {
        $out = [];
        foreach ($in as $k => $v) {
            $out[$k === 'log_ok_invocations' ? 'logOkInvocations' : $k] = $v;
        }
        return $out;
    }

    /** @param list<string> $allowed */
    private static function checkKeys(array $in, array $allowed): void
    {
        foreach (array_keys($in) as $k) {
            if (!in_array($k, $allowed, true)) {
                throw ApprovalChecks::invalid(sprintf('unknown field "%s"; allowed: %s', (string) $k, implode(', ', $allowed)), ['field' => (string) $k]);
            }
        }
    }

    /** Every trigger of the function, newest first. Not paginated. */
    public function list(mixed $name): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->path($name));
    }

    /**
     * Create an event trigger; answers 201 with the trigger.
     *
     * @param array{collection: string, events: list<string>, filter?: array<string, mixed>|null, enabled?: bool, log_ok_invocations?: bool} $input
     *        `collection` is an existing collection (`^[a-zA-Z_][a-zA-Z0-9_]*$`, up to 128 characters); `events` lists
     *        1 to 4 of insert, update, delete, upsert; `filter` is a predicate over the record (omit or null to fire on
     *        every matching event); `enabled` defaults to true; `log_ok_invocations` defaults to false.
     */
    public function create(mixed $name, array $input): Envelope
    {
        self::checkKeys($input, self::CREATE_KEYS);
        $collection = $input['collection'] ?? null;
        if (!is_string($collection) || strlen($collection) > 128 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $collection) !== 1) {
            throw ApprovalChecks::invalid('collection must match ^[a-zA-Z_][a-zA-Z0-9_]*$ (1 to 128 characters)', ['collection' => $collection]);
        }
        self::checkEvents($input['events'] ?? null);
        self::checkFilter($input);
        self::checkFlag($input, 'enabled');
        self::checkFlag($input, 'log_ok_invocations');
        $path = $this->path($name);
        return HttpTransport::request($this->config, 'POST', $path, self::wire($input));
    }

    /**
     * Change a trigger. Send at least one of `events`, `filter`, `enabled`, `log_ok_invocations`. `events` replaces the
     * whole list; an array `filter` replaces the filter and an explicit null clears it. `collection` cannot be changed.
     *
     * @param array{events?: list<string>, filter?: array<string, mixed>|null, enabled?: bool, log_ok_invocations?: bool} $patch
     */
    public function update(mixed $name, mixed $trigger_id, array $patch): Envelope
    {
        self::checkKeys($patch, self::UPDATE_KEYS);
        if ($patch === []) {
            throw ApprovalChecks::invalid('patch needs at least one of: ' . implode(', ', self::UPDATE_KEYS));
        }
        if (array_key_exists('events', $patch)) {
            self::checkEvents($patch['events']);
        }
        self::checkFilter($patch);
        self::checkFlag($patch, 'enabled');
        self::checkFlag($patch, 'log_ok_invocations');
        $path = $this->path($name, '/' . ApprovalChecks::id($trigger_id, 'trigger'));
        return HttpTransport::request($this->config, 'PATCH', $path, self::wire($patch));
    }

    /** Delete a trigger. Answers 204 with no body, so `data` is null; deleting again is a 404. */
    public function delete(mixed $name, mixed $trigger_id): Envelope
    {
        $path = $this->path($name, '/' . ApprovalChecks::id($trigger_id, 'trigger'));
        return HttpTransport::request($this->config, 'DELETE', $path);
    }
}
