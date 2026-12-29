<?php

declare(strict_types=1);

namespace K9o;

/**
 * Org-plane bound namespace — $client->org. Singular
 * bound-org namespace (distinct from $client->orgs collection): members /
 * groups / auditLog / gate (roles + idpProviders) + defaultLlm.
 * Org-plane routes live on the org host without the @<projectSlug>/ prefix.
 *
 * Sub-namespace helper classes live in this file (loaded with Org;
 * instantiated only here) to avoid PSR-4 one-file-per-class ceremony.
 */
final class Org
{
    public readonly OrgMembers $members;
    public readonly OrgGroups $groups;
    public readonly OrgAuditLog $auditLog;
    public readonly OrgGate $gate;
    public readonly Org\DefaultLlm $defaultLlm;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->members = new OrgMembers($config);
        $this->groups = new OrgGroups($config);
        $this->auditLog = new OrgAuditLog($config);
        $this->gate = new OrgGate($config);
        $this->defaultLlm = new Org\DefaultLlm($config);
    }

    /** GET /org — the current org (slug + name + status). */
    public function get(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('org'));
    }
}

/** @internal */
final class OrgMembers
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * GET /members. `$status` is the stored membership status ('active' or 'suspended'); `$acceptanceStatus` is
     * 'accepted' or 'pending'.
     */
    public function list(?string $status = null, ?string $userId = null, ?string $role = null, ?string $acceptanceStatus = null, ?string $state = null): Envelope
    {
        $q = [];
        if ($userId !== null) $q['user_id'] = $userId;
        if ($role !== null) $q['role'] = $role;
        if ($acceptanceStatus !== null) $q['acceptance_status'] = $acceptanceStatus;
        if ($status !== null) $q['status'] = $status;
        if ($state !== null) $q['state'] = $state;
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('members'), null, $q);
    }

    /** POST /members { email, role } */
    public function invite(string $email, string $role): Envelope
    {
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('members'), ['email' => $email, 'role' => $role]);
    }

    public function remove(string $userId): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::orgPath('members/' . rawurlencode($userId)));
    }
}

/** @internal Read-only: the gateway has no group create or delete. */
final class OrgGroups
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** GET /groups — optionally only the groups `$userId` belongs to. */
    public function list(?string $userId = null): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('groups'), null,
            $userId !== null ? ['user_id' => $userId] : []);
    }

    public function get(string $groupId): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('groups/' . rawurlencode($groupId)));
    }
}

/** @internal */
final class OrgAuditLog
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * GET /audit-log. The filters are the project audit log's (see `Audit::query`): type (a literal prefix), actorId,
     * actorKind, outcome, targetKind, targetId, after, before, limit (1 to 200) and cursor.
     *
     * @param array<string, mixed> $filters
     */
    public function query(array $filters = []): Envelope
    {
        $q = Audit::queryParams($filters);
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('audit-log'), null, $q);
    }
}

/** @internal */
final class OrgGate
{
    public readonly OrgRoles $roles;
    public readonly OrgIdpProviders $idpProviders;

    public function __construct(HttpClientConfig $config)
    {
        $this->roles = new OrgRoles($config);
        $this->idpProviders = new OrgIdpProviders($config);
    }
}

/** @internal Org role grants (/role-grants). */
final class OrgRoles
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** GET /role-grants (active grants). */
    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('role-grants'));
    }

    /** POST /role-grants { user_id, role, decision_reason? } */
    public function grant(string $userId, string $role, ?string $decisionReason = null): Envelope
    {
        $body = ['user_id' => $userId, 'role' => $role];
        if ($decisionReason !== null) $body['decision_reason'] = $decisionReason;
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('role-grants'), $body);
    }

    public function get(string $grantId): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('role-grants/' . rawurlencode($grantId)));
    }

    /** DELETE /role-grants/<id> with an optional { decision_reason } body. */
    public function revoke(string $grantId, ?string $decisionReason = null): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::orgPath('role-grants/' . rawurlencode($grantId)),
            $decisionReason !== null ? ['decision_reason' => $decisionReason] : null);
    }
}

/** @internal The org's identity providers (/identity-providers). */
final class OrgIdpProviders
{
    private const CREATE_OPTIONAL = [
        'redirectUri' => 'redirect_uri', 'metadataUrl' => 'metadata_url', 'attributeMap' => 'attribute_map', 'enabled' => 'enabled',
    ];

    private const PATCH_FIELDS = self::CREATE_OPTIONAL + [
        'displayName' => 'display_name', 'clientId' => 'client_id', 'clientSecretRef' => 'client_secret_ref',
        'samlIdpInitiated' => 'saml_idp_initiated',
    ];

    public function __construct(private readonly HttpClientConfig $config) {}

    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('identity-providers'));
    }

    /**
     * POST /identity-providers { idp_provider, display_name, client_id, client_secret_ref, ... }.
     *
     * idpProvider: google github microsoft oidc saml scim ldap active_directory apple facebook twitter.
     * clientSecretRef: the OAuth client secret itself (the name is
     * kept for compatibility); the gateway encrypts it and never returns it. `$opts` keys: redirectUri, metadataUrl, attributeMap, enabled.
     *
     * @param array{redirectUri?: string, metadataUrl?: ?string, attributeMap?: array<string, mixed>, enabled?: bool} $opts
     */
    public function create(string $idpProvider, string $displayName, string $clientId, string $clientSecretRef, array $opts = []): Envelope
    {
        $body = [
            'idp_provider' => $idpProvider, 'display_name' => $displayName, 'client_id' => $clientId,
            'client_secret_ref' => $clientSecretRef,
        ];
        foreach ($opts as $k => $v) {
            if (!is_string($k) || !isset(self::CREATE_OPTIONAL[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown idpProviders.create option "%s"', (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            $body[self::CREATE_OPTIONAL[$k]] = $v;
        }
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('identity-providers'), $body);
    }

    public function get(string $idpId): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('identity-providers/' . rawurlencode($idpId)));
    }

    /**
     * PATCH /identity-providers/<id>. `$patch` keys: displayName, clientId, clientSecretRef, redirectUri,
     * metadataUrl, attributeMap, enabled, samlIdpInitiated; any other key is refused.
     *
     * @param array<string, mixed> $patch
     */
    public function configure(string $idpId, array $patch): Envelope
    {
        return HttpTransport::request($this->config, 'PATCH', UrlGrammar::orgPath('identity-providers/' . rawurlencode($idpId)),
            $patch === [] ? new \stdClass() : Options::wire($patch, self::PATCH_FIELDS, 'idpProviders.configure'));
    }

    public function delete(string $idpId): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::orgPath('identity-providers/' . rawurlencode($idpId)));
    }
}
