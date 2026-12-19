<?php

declare(strict_types=1);

namespace Mailcow\MtaRelay;

/**
 * Reads bounce and complaint reports that arrive at a relay return-path or feedback-loop address.
 *
 *  - Delivery status notifications (RFC 3464, `multipart/report; report-type=delivery-status`): one event per
 *    recipient whose Action is `failed`. Delayed, delivered and relayed notices are not results and are skipped.
 *  - Abuse reports (ARF, RFC 5965, `multipart/report; report-type=feedback-report`): one `complained` event.
 *
 * Every event carries the Message-ID of the original message, which is how it is tied back to the relay
 * login that sent it. Mail that is neither kind of report returns no events.
 */
final class FeedbackParser
{
    /**
     * @return list<array{type: string, recipient: ?string, status: ?string, diagnostic: ?string,
     *                    message_id: ?string, feedback_type: ?string}>
     */
    public static function parse(string $raw): array
    {
        [$headers, $body] = self::split($raw);
        $contentType = self::header($headers, 'content-type') ?? '';
        if (!preg_match('/^\s*multipart\/report\b/i', $contentType)) {
            return [];
        }
        $reportType = strtolower(self::param($contentType, 'report-type') ?? '');
        $parts = self::parts($body, self::param($contentType, 'boundary'));
        if ($reportType === 'delivery-status') {
            return self::deliveryStatus($parts);
        }
        if ($reportType === 'feedback-report') {
            return self::feedbackReport($parts);
        }
        return [];
    }

    /** @param list<array{headers: array<string, string>, body: string}> $parts */
    private static function deliveryStatus(array $parts): array
    {
        $status = self::partOfType($parts, ['message/delivery-status', 'message/global-delivery-status']);
        if ($status === null) {
            return [];
        }
        $messageId = self::originalMessageId($parts);
        $events = [];
        // Per-message fields come first; each recipient's fields follow, separated by blank lines.
        $groups = preg_split('/\r?\n\s*\r?\n/', trim($status['body'])) ?: [];
        foreach (array_slice($groups, 1) as $group) {
            $fields = self::fields($group);
            if (strtolower(trim($fields['action'] ?? '')) !== 'failed') {
                continue;
            }
            $recipient = self::address($fields['final-recipient'] ?? $fields['original-recipient'] ?? '');
            if ($recipient === null) {
                continue;
            }
            $code = preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $fields['status'] ?? '', $m) ? $m[1] : null;
            $diagnostic = isset($fields['diagnostic-code'])
                ? trim(preg_replace('/^\s*[a-z0-9-]+\s*;\s*/i', '', $fields['diagnostic-code']) ?? '') : null;
            $events[] = [
                'type' => 'bounced',
                'recipient' => $recipient,
                'status' => $code ?? '5.0.0',
                'diagnostic' => $diagnostic === '' ? null : mb_substr((string)$diagnostic, 0, 500),
                'message_id' => $messageId,
                'feedback_type' => null,
            ];
        }
        return $events;
    }

    /** @param list<array{headers: array<string, string>, body: string}> $parts */
    private static function feedbackReport(array $parts): array
    {
        $report = self::partOfType($parts, ['message/feedback-report']);
        if ($report === null) {
            return [];
        }
        $fields = self::fields($report['body']);
        $original = self::partOfType($parts, ['message/rfc822', 'text/rfc822-headers']);
        $originalHeaders = $original === null ? [] : self::split($original['body'])[0];
        // Providers redact the copy's To header, so only the report's own field is trusted; without it the
        // ingester falls back to where the original message was delivered.
        $recipient = self::address($fields['original-rcpt-to'] ?? '');
        return [[
            'type' => 'complained',
            'recipient' => $recipient,
            'status' => null,
            'diagnostic' => null,
            'message_id' => self::messageId(self::header($originalHeaders, 'message-id')),
            'feedback_type' => strtolower(trim($fields['feedback-type'] ?? 'abuse')) ?: 'abuse',
        ]];
    }

    /** @param list<array{headers: array<string, string>, body: string}> $parts */
    private static function originalMessageId(array $parts): ?string
    {
        $original = self::partOfType($parts, ['message/rfc822', 'text/rfc822-headers', 'message/global',
            'message/global-headers']);
        if ($original === null) {
            return null;
        }
        return self::messageId(self::header(self::split($original['body'])[0], 'message-id'));
    }

    /**
     * @param list<array{headers: array<string, string>, body: string}> $parts
     * @param list<string> $types
     */
    private static function partOfType(array $parts, array $types): ?array
    {
        foreach ($parts as $part) {
            $type = strtolower(trim(explode(';', $part['headers']['content-type'] ?? '')[0]));
            if (in_array($type, $types, true)) {
                return $part;
            }
        }
        return null;
    }

    /** @return list<array{headers: array<string, string>, body: string}> */
    private static function parts(string $body, ?string $boundary): array
    {
        if ($boundary === null || $boundary === '') {
            return [];
        }
        $chunks = explode('--' . $boundary, $body);
        $parts = [];
        foreach (array_slice($chunks, 1) as $chunk) {
            if (str_starts_with($chunk, '--')) {
                break; // closing boundary
            }
            [$headers, $content] = self::split(ltrim($chunk, "\r\n"));
            $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
            if ($encoding === 'base64') {
                $content = (string)base64_decode(preg_replace('/\s+/', '', $content) ?? '', false);
            } elseif ($encoding === 'quoted-printable') {
                $content = quoted_printable_decode($content);
            }
            $parts[] = ['headers' => $headers, 'body' => $content];
        }
        return $parts;
    }

    /** @return array{0: array<string, string>, 1: string} headers (lower-case names, unfolded) and body */
    private static function split(string $raw): array
    {
        $pieces = preg_split('/\r?\n\r?\n/', $raw, 2) ?: [''];
        return [self::fields($pieces[0]), $pieces[1] ?? ''];
    }

    /** @return array<string, string> first value of each field, names lower-cased, continuation lines joined */
    private static function fields(string $block): array
    {
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $block) ?? $block;
        $fields = [];
        foreach (preg_split('/\r?\n/', $unfolded) ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9-]+)\s*:\s*(.*)$/', $line, $m)) {
                $name = strtolower($m[1]);
                $fields[$name] ??= trim($m[2]);
            }
        }
        return $fields;
    }

    /** @param array<string, string> $headers */
    private static function header(array $headers, string $name): ?string
    {
        return $headers[$name] ?? null;
    }

    private static function param(string $value, string $name): ?string
    {
        if (preg_match('/;\s*' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $value, $m)) {
            return $m[1] !== '' ? $m[1] : ($m[2] ?? null);
        }
        return null;
    }

    private static function address(string $value): ?string
    {
        $value = preg_replace('/^\s*rfc822\s*;\s*/i', '', $value) ?? $value;
        if (preg_match('/<?([^<>\s;]+@[^<>\s;]+)>?/', $value, $m)) {
            $address = strtolower(trim($m[1], " \t\"'"));
            return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
        }
        return null;
    }

    private static function messageId(?string $value): ?string
    {
        if ($value === null || !preg_match('/<?([^<>\s]+@[^<>\s]+)>?/', $value, $m)) {
            return null;
        }
        return mb_substr($m[1], 0, 255);
    }
}
