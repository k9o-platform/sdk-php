<?php

declare(strict_types=1);

namespace K9o;

/**
 * Pending-change queue — $client->approvals.
 *
 *   list($status, $limit, $cursor)       GET  /@<slug>/pending-approvals
 *   get($id)                             GET  /@<slug>/pending-approvals/<id>
 *   approve($id, $reason)                POST /@<slug>/pending-approvals/<id>/approve
 *   reject($id, $reason)                 POST /@<slug>/pending-approvals/<id>/reject
 *   bulk($action, $criteria, $reason)    POST /@<slug>/pending-approvals/bulk
 *   comments->add($pendingId, $body, $visibility)         POST /@<slug>/pending-approvals/<pendingId>/comments
 *   comments->list($pendingId, $limit, $cursor)           GET  /@<slug>/pending-approvals/<pendingId>/comments
 *
 * `list` pages newest first: it returns up to `$limit` changes (1 to 200, default 50) and `$response->meta->cursor->next`
 * is the `$cursor` of the next page, null on the last. `approve` can answer 200 with `status` still `pending_approval`:
 * the approval is recorded and more approvers are needed. `bulk` answers 200 even when rows fail: each failed row is in
 * `data['failed']` as `id`, `code` and `reason` (an empty list when none), so compare `affected_ids` with what you intended.
 * A bad argument throws KError K9O_INVALID_FIELD_VALUE before any request is sent.
 */
final class Approvals
{
    /** Comments on a pending change: `add` and `list`. */
    public readonly ApprovalComments $comments;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->comments = new ApprovalComments($config);
    }

    private function path(string $tail = ''): string
    {
        return UrlGrammar::projectPath(ApprovalChecks::projectSlug($this->config, 'approvals'), 'pending-approvals' . $tail);
    }

    /**
     * Pending changes, newest first, one page at a time.
     *
     * @param string|null $status one of pending_approval, approved, rejected, expired, redeemed
     * @param mixed $limit        1 to 200 (int); the gateway defaults to 50
     * @param string|null $cursor `$response->meta->cursor->next` of the previous page; use it with the same `$status`
     */
    public function list(?string $status = null, mixed $limit = null, ?string $cursor = null): Envelope
    {
        ApprovalChecks::limit($limit);
        $query = [];
        if ($status !== null) {
            $query['status'] = $status;
        }
        if ($limit !== null) {
            $query['limit'] = $limit;
        }
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        return HttpTransport::request($this->config, 'GET', $this->path(), null, $query);
    }

    /** One pending change. Members who are not queue admins can read only their own. */
    public function get(mixed $id): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->path('/' . ApprovalChecks::id($id, 'approval')));
    }

    /** Approve a pending change. Read `status` on the answer: `pending_approval` means more approvers are needed. */
    public function approve(mixed $id, ?string $reason = null): Envelope
    {
        $seg = ApprovalChecks::id($id, 'approval');
        return HttpTransport::request($this->config, 'POST', $this->path("/$seg/approve"), $reason === null ? new \stdClass() : ['reason' => $reason]);
    }

    /** Reject a pending change. `$reason` is required and must not be empty. */
    public function reject(mixed $id, mixed $reason): Envelope
    {
        $seg = ApprovalChecks::id($id, 'approval');
        return HttpTransport::request($this->config, 'POST', $this->path("/$seg/reject"), ['reason' => ApprovalChecks::reason($reason)]);
    }

    /**
     * Approve or reject every pending change matching `$criteria` (a predicate array). `$reason` is required to
     * reject. The call answers 200 even when rows fail: `data['failed']` lists each as `id`, `code` and `reason` (empty when
     * none), and rows already decided stay decided. Compare `affected_ids` with what you intended.
     *
     * @param mixed $criteria
     */
    public function bulk(mixed $action, mixed $criteria, mixed $reason = null): Envelope
    {
        if ($action !== 'approve' && $action !== 'reject') {
            throw ApprovalChecks::invalid('action must be "approve" or "reject"', ['action' => $action]);
        }
        $body = ['action' => $action, 'criteria' => ApprovalChecks::predicate($criteria, 'criteria')];
        if ($action === 'reject') {
            $body['reason'] = ApprovalChecks::reason($reason);
        } elseif ($reason !== null) {
            $body['reason'] = $reason;
        }
        $res = HttpTransport::request($this->config, 'POST', $this->path('/bulk'), $body);
        if (is_array($res->data) && !isset($res->data['failed'])) {
            return new Envelope($res->data + ['failed' => []], $res->meta);
        }
        return $res;
    }
}

/**
 * Comments on a pending change — $client->approvals->comments.
 *
 *   add($pendingId, $body, $visibility)    POST /@<slug>/pending-approvals/<pendingId>/comments
 *   list($pendingId, $limit, $cursor)      GET  /@<slug>/pending-approvals/<pendingId>/comments
 *
 * A comment is never a decision. It is plain text with a `visibility` that is fixed when it is posted; there is no edit
 * and no delete. Posting needs a session (a personal access token alone is refused with K9O_RBAC_DENY). A bad argument
 * throws KError K9O_INVALID_FIELD_VALUE before any request is sent.
 */
final class ApprovalComments
{
    public const VISIBILITIES = ['everyone', 'approvers_only'];

    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(string $pendingId): string
    {
        $seg = ApprovalChecks::id($pendingId, 'pending approval');
        return UrlGrammar::projectPath(ApprovalChecks::projectSlug($this->config, 'approvals'), "pending-approvals/$seg/comments");
    }

    /**
     * Post a comment on a pending change; answers 201 with `data` `id` (`acm_...`), `case_id`, `author_id`,
     * `visibility`, `body` and `created_at`.
     *
     * `$body` is plain text of 1 to 4000 characters. `$visibility` is `everyone` (everyone who can read the change) or
     * `approvers_only` (only people eligible to decide it; the person who asked for the change may post `everyone` only).
     * Gateway refusals arrive as KError: K9O_APPROVAL_COMMENT_NOT_ELIGIBLE (403), K9O_APPROVAL_COMMENT_CLOSED (409, the
     * change is decided, expired or cancelled), K9O_INVALID_FIELD_VALUE (400), K9O_NOT_FOUND (404), K9O_RBAC_DENY (403).
     */
    public function add(mixed $pendingId, mixed $body, mixed $visibility): Envelope
    {
        if (!is_string($pendingId) || $pendingId === '') {
            throw ApprovalChecks::invalid('pending approval id must be a non-empty string');
        }
        if (!is_string($body) || mb_strlen($body, 'UTF-8') < 1 || mb_strlen($body, 'UTF-8') > 4000) {
            throw ApprovalChecks::invalid('body must be a string of 1 to 4000 characters', ['field' => 'body']);
        }
        if (!is_string($visibility) || !in_array($visibility, self::VISIBILITIES, true)) {
            throw ApprovalChecks::invalid('visibility must be "everyone" or "approvers_only"', ['field' => 'visibility']);
        }
        return HttpTransport::request($this->config, 'POST', $this->path($pendingId), ['body' => $body, 'visibility' => $visibility]);
    }

    /**
     * Comments on a pending change, oldest first, one page at a time: `data` is the list, only the comments the caller
     * may see. `$response->meta->cursor->next` is the `$cursor` of the next page, null on the last.
     *
     * @param mixed $limit        1 to 200 (int); the gateway defaults to 50
     * @param string|null $cursor `$response->meta->cursor->next` of the previous page (an unusable one is 400 K9O_INVALID_CURSOR)
     */
    public function list(mixed $pendingId, mixed $limit = null, ?string $cursor = null): Envelope
    {
        if (!is_string($pendingId) || $pendingId === '') {
            throw ApprovalChecks::invalid('pending approval id must be a non-empty string');
        }
        ApprovalChecks::limit($limit);
        $query = [];
        if ($limit !== null) {
            $query['limit'] = $limit;
        }
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        return HttpTransport::request($this->config, 'GET', $this->path($pendingId), null, $query);
    }
}
