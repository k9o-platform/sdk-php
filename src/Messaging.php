<?php

declare(strict_types=1);

namespace K9o;

/**
 * Messaging — $client->messaging, the project's messaging surface for operators.
 *
 *   endUserDevices($endUserId)   GET /@<slug>/messaging/end-users/<endUserId>/devices
 *
 * An end user's own push devices (register, refresh, remove, list) are an end-user surface and live under `$client->gate`.
 *
 * The route answers only at the project's home region. Elsewhere the gateway answers 308 with the home region's host;
 * the client follows that redirect once, to the same organization's regional gateway host over https, and sends the
 * token there. Any other redirect is refused with `K9O_REDIRECT_REFUSED`.
 */
final class Messaging
{
    private const END_USER_ID_MAX = 67;

    public function __construct(private readonly HttpClientConfig $config)
    {
    }

    /**
     * How many push devices an end user has, in total and by platform. Needs a project member whose role reads
     * messaging. `data` is `['end_user_id' => ..., 'count' => int, 'platforms' => [['platform' => 'ios'|'android',
     * 'count' => int]]]`; it never carries a device id or a token.
     *
     * An empty id, one over 67 characters, `.`, `..` or a `%2e` spelling of either throws `K9O_INVALID_FIELD_VALUE`
     * (context `field` `endUserId`, `reason` `required`, `too_long` or `dot_segment`) before a request is sent; the
     * value is never echoed. The gateway answers 400 `K9O_INVALID_FIELD_VALUE` for an id that is not an end user id,
     * and 403 `K9O_RBAC_DENY`, `K9O_ACCESS_DENIED` or `K9O_IAM_POLICY_DENIED` for a caller that may not read.
     */
    public function endUserDevices(mixed $endUserId): Envelope
    {
        $slug = ApprovalChecks::projectSlug($this->config, 'messaging');
        UrlGrammar::validateSlug($slug, 'project');
        $seg = self::segment($endUserId, 'endUserId', self::END_USER_ID_MAX);
        return HttpTransport::request(
            $this->config,
            'GET',
            UrlGrammar::projectPath($slug, 'messaging/end-users/' . $seg . '/devices'),
            null,
            [],
            [],
            false,
            null,
            true
        );
    }

    /**
     * One path segment, percent-encoded. Empty, too long, `.` and `..` are refused, and so is a value that becomes `.`
     * or `..` once `%2e` is read as a dot, so no encoding walks the path up or sideways.
     */
    private static function segment(mixed $value, string $field, int $max): string
    {
        if (!is_string($value) || $value === '') {
            throw self::refuse($field, 'required');
        }
        if (strlen($value) > $max) {
            throw self::refuse($field, 'too_long');
        }
        if (in_array(str_ireplace('%2e', '.', $value), ['.', '..'], true)) {
            throw self::refuse($field, 'dot_segment');
        }
        return rawurlencode($value);
    }

    private static function refuse(string $field, string $reason): KError
    {
        return new KError(
            'K9O_INVALID_FIELD_VALUE',
            sprintf('%s is not valid: %s', $field, str_replace('_', ' ', $reason)),
            ['field' => $field, 'reason' => $reason]
        );
    }
}
