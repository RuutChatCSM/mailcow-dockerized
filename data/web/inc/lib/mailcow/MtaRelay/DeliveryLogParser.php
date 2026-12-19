<?php

declare(strict_types=1);

namespace Mailcow\MtaRelay;

/**
 * Reads Postfix log messages for the Convert SMTP relay.
 *
 * Two kinds of line matter:
 *  - smtpd accepting a message from an authenticated relay login:
 *    `4Xyz...: client=host[1.2.3.4], sasl_method=PLAIN, sasl_username=relay-t-...@login.example`
 *  - a delivery attempt or result for one recipient (smtp/lmtp/error/discard and the relay transports):
 *    `4Xyz...: to=<a@b.example>, relay=..., delay=1, delays=..., dsn=2.0.0, status=sent (250 Ok ...)`
 *  - qmgr giving up on a message: `4Xyz...: from=<s@d.example>, status=expired, returned to sender`
 *  - cleanup recording the Message-ID header: `4Xyz...: message-id=<abc@d.example>`
 *
 * Anything else returns null.
 */
final class DeliveryLogParser
{
    private const QUEUE_ID = '([0-9A-Za-z]{5,})';

    /**
     * @return array{type: string, queue_id: string, ...}|null
     */
    public static function parse(string $program, string $message): ?array
    {
        $message = trim($message);

        if (str_ends_with($program, '/smtpd')
            && preg_match('/^' . self::QUEUE_ID . ': client=.*\bsasl_username=([^,\s]+)/', $message, $m)) {
            return ['type' => 'sasl', 'queue_id' => $m[1], 'username' => strtolower($m[2])];
        }

        if (str_ends_with($program, '/cleanup')
            && preg_match('/^' . self::QUEUE_ID . ': message-id=<?([^<>\s]+)>?/', $message, $m)) {
            return ['type' => 'message_id', 'queue_id' => $m[1], 'message_id' => $m[2]];
        }

        if (str_ends_with($program, '/qmgr')
            && preg_match('/^' . self::QUEUE_ID . ': from=<[^>]*>, status=expired\b/', $message, $m)) {
            return ['type' => 'expired', 'queue_id' => $m[1]];
        }

        if (str_ends_with($program, '/smtpd')
            || !preg_match('/^' . self::QUEUE_ID . ': to=<([^>]+)>,(.*)$/', $message, $m)) {
            return null;
        }

        $rest = $m[3];
        if (!preg_match('/\bstatus=(sent|bounced|deferred)\b(?:\s+\((.*)\))?\s*$/', $rest, $status)) {
            return null;
        }

        $relay = preg_match('/\brelay=([^,\s]+)/', $rest, $r) ? $r[1] : null;
        $dsn = preg_match('/\bdsn=([0-9]\.[0-9]{1,3}\.[0-9]{1,3})/', $rest, $d) ? $d[1] : null;

        return [
            'type' => 'delivery',
            'queue_id' => $m[1],
            'recipient' => strtolower($m[2]),
            'status' => $status[1],
            'dsn' => $dsn,
            'relay' => $relay,
            'response' => isset($status[2]) ? mb_substr($status[2], 0, 500) : null,
        ];
    }
}
