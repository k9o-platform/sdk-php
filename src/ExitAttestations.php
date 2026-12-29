<?php

declare(strict_types=1);

namespace K9o;

/**
 * Exit attestations — $client->exit->attestations. An attestation is a ledger event (the `KEY_PURGED` event is the
 * receipt that the project's key was destroyed):
 * `['sequenceNumber', 'eventId', 'projectId', 'orgId', 'eventType', 'payload' (array), 'canonicalPayloadBytes',
 * 'actorId', 'timestamp', 'hash', 'previousHash']`. `payload` is for reading and filtering; verify against
 * `canonicalPayloadBytes`, the exact bytes the hash covers. `previousHash` is null for the first event.
 */
final class ExitAttestations
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * The project's exit attestations as the key service returns them (not paged); `data` is a list, and a
     * non-list answer reads as an empty list.
     * Errors: 401, 403, 404 `K9O_NOT_FOUND`, 501 `K9O_NOT_IMPLEMENTED`, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     */
    public function list(): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'exit');
        $r = HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'exit/attestations'));
        return is_array($r->data) && array_is_list($r->data) ? $r : new Envelope([], $r->meta);
    }

    /**
     * One exit attestation by its id (percent-encoded in the path). An empty id throws `K9O_INVALID_FIELD_VALUE`
     * before anything is sent.
     * Errors: as `list`, and 404 `K9O_NOT_FOUND` for an id the project does not have.
     */
    public function get(string $attestationId): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'exit');
        $seg = DatasetChecks::segment($attestationId, 'attestationId');
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'exit/attestations/' . $seg));
    }
}
