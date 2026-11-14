<?php

declare(strict_types=1);

namespace K9o;

/**
 * End users — $client->end_users, the people who sign in to the project's own apps.
 *
 *   list($status, $q, $limit, $cursor)   GET    /@<slug>/end-users
 *   get($id)                             GET    /@<slug>/end-users/<id>
 *   role_grants->list($end_user_id)         GET    /@<slug>/end-user-role-grants
 *   role_grants->grant($end_user_id, $role) POST   /@<slug>/end-user-role-grants
 *   role_grants->revoke($grant_id)         DELETE /@<slug>/end-user-role-grants/<grant_id>
 *
 * Listing and reading end users needs the project admin role. Role grants are created and revoked by project admins;
 * reading them is open to a wider set of project roles.
 * A bad argument throws KError K9O_INVALID_FIELD_VALUE before any request is sent.
 */
final class EndUsers
{
    /** Role grants of end users. */
    public readonly EndUserRoleGrants $role_grants;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->role_grants = new EndUserRoleGrants($config);
    }

    /**
     * End users, newest first, one page at a time.
     *
     * @param string|null $status `active`, `locked`, `deleted` or `all`; the default is active and locked users
     * @param string|null $q      email prefix (case-sensitive), up to 320 characters
     * @param mixed       $limit  1 to 200 (int); the gateway defaults to 50
     */
    public function list(?string $status = null, ?string $q = null, mixed $limit = null, ?string $cursor = null): Envelope
    {
        $slug = ApprovalChecks::project_slug($this->config, 'end_users');
        ApprovalChecks::limit($limit);
        if ($status !== null && !in_array($status, ['active', 'locked', 'deleted', 'all'], true)) {
            throw ApprovalChecks::invalid('status must be one of active, locked, deleted, all', ['status' => $status]);
        }
        if ($q !== null && strlen($q) > 320) {
            throw ApprovalChecks::invalid('q must be at most 320 characters');
        }
        $query = [];
        if ($status !== null) $query['status'] = $status;
        if ($q !== null) $query['q'] = $q;
        if ($limit !== null) $query['limit'] = (string) $limit;
        if ($cursor !== null) $query['cursor'] = $cursor;
        return HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'end-users'), null, $query);
    }

    /** One end user. An unknown id is a 404 `K9O_END_USER_NOT_FOUND`. */
    public function get(mixed $id): Envelope
    {
        $slug = ApprovalChecks::project_slug($this->config, 'end_users');
        return HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'end-users/' . ApprovalChecks::id($id, 'end user')));
    }
}
