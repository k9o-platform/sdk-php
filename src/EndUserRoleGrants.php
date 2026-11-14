<?php

declare(strict_types=1);

namespace K9o;

/** Role grants of end users — $client->end_users->role_grants. A role is a free string (1 to 128 characters), not a fixed list. */
final class EndUserRoleGrants
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(string $tail = ''): string
    {
        return UrlGrammar::project_path(ApprovalChecks::project_slug($this->config, 'end_users'), 'end-user-role-grants' . $tail);
    }

    private static function text(mixed $value, string $what, int $max): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > $max) {
            throw ApprovalChecks::invalid("$what must be a string of 1 to $max characters");
        }
        return $value;
    }

    /**
     * The active grants, oldest first. Not paginated. `data` is the list of grants (the gateway wraps it in
     * `grants`; the SDK unwraps it). An unknown `$end_user_id` answers an empty list.
     */
    public function list(?string $end_user_id = null): Envelope
    {
        $query = $end_user_id !== null ? ['endUserId' => $end_user_id] : [];
        $r = HttpTransport::request($this->config, 'GET', $this->path(), null, $query);
        return new Envelope(is_array($r->data) ? ($r->data['grants'] ?? []) : [], $r->meta);
    }

    /**
     * Give an end user a role; `data` is the grant (`id`, `endUserId`, `role`, `grantedAt`, `grantedBy`).
     * Granting a role the user already holds is a 400 `K9O_INVALID_FIELD_VALUE`; an unknown end user is a 404
     * `K9O_NOT_FOUND`. A revoked role can be granted again.
     */
    public function grant(mixed $end_user_id, mixed $role): Envelope
    {
        $body = ['endUserId' => self::text($end_user_id, 'endUserId', 64), 'role' => self::text($role, 'role', 128)];
        $r = HttpTransport::request($this->config, 'POST', $this->path(), $body);
        return new Envelope(is_array($r->data) ? ($r->data['grant'] ?? null) : null, $r->meta);
    }

    /**
     * Revoke a grant (it is kept, marked revoked). `data` is `['revoked' => bool, 'revokedAt' => ?string]`. An unknown
     * or already revoked id is not an error: `revoked` is false and `revokedAt` null.
     */
    public function revoke(mixed $grant_id): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->path('/' . rawurlencode(self::text($grant_id, 'grant id', 256))));
    }
}
