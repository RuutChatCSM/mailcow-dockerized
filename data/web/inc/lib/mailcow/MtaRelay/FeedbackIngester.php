<?php

declare(strict_types=1);

namespace Mailcow\MtaRelay;

use PDO;
use PDOException;

/**
 * Records bounce and complaint reports for relayed mail.
 *
 * The `mta-relay-feedback` Postfix pipe LPUSHes every message that arrives at a relay return-path
 * (`bounce@rm-bounce.<customer domain>`) or feedback-loop domain onto `MTA_RELAY_FEEDBACK`. Each report is
 * parsed and tied to the relay login that sent the original message through its Message-ID, which
 * DeliveryIngester stored when Postfix accepted it. Results join the same `mta_relay_deliveries` table
 * with `source = feedback`, so Ruut Mail and Convert read them through the delivery feed they already use.
 */
final class FeedbackIngester
{
    public const LIST = 'MTA_RELAY_FEEDBACK';
    public const FAILED_LIST = 'MTA_RELAY_FEEDBACK_UNMATCHED';
    private const UNMATCHED_KEEP = 500;

    /** @param \Redis|object $redis anything with rPop/rPush/lPush/lTrim/get */
    public function __construct(private PDO $pdo, private object $redis)
    {
    }

    /** @return int recorded rows */
    public function run(int $maxMessages = 2000): int
    {
        $recorded = 0;
        for ($i = 0; $i < $maxMessages; $i++) {
            $raw = $this->redis->rPop(self::LIST);
            if ($raw === false || $raw === null) {
                break;
            }
            try {
                $recorded += $this->handle((string)$raw);
            } catch (PDOException $e) {
                $this->redis->rPush(self::LIST, $raw);
                throw $e;
            }
        }
        return $recorded;
    }

    private function handle(string $raw): int
    {
        $recorded = 0;
        $matched = false;
        foreach (FeedbackParser::parse($raw) as $event) {
            $origin = $this->origin($event['message_id']);
            if ($origin === null) {
                continue;
            }
            $matched = true;
            foreach ($this->recipients($event['recipient'], $origin['queue_id']) as $recipient) {
                $recorded += DeliveryIngester::record($this->pdo, [
                    'queue_id' => $origin['queue_id'],
                    'username' => $origin['username'],
                    'recipient' => $recipient,
                    'status' => $event['type'],
                    'dsn' => $event['status'],
                    'relay' => null,
                    'response' => $event['diagnostic'],
                    'message_id' => $event['message_id'],
                    'source' => 'feedback',
                    'feedback_type' => $event['feedback_type'],
                    'logged_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
        }
        if (!$matched) {
            // Keep a short tail of reports we could not place, for support to look at
            $this->redis->lPush(self::FAILED_LIST, mb_substr($raw, 0, 65536));
            $this->redis->lTrim(self::FAILED_LIST, 0, self::UNMATCHED_KEEP - 1);
        }
        return $recorded;
    }

    /** @return array{queue_id: string, username: string}|null */
    private function origin(?string $messageId): ?array
    {
        if ($messageId === null || $messageId === '') {
            return null;
        }
        $stored = $this->redis->get(DeliveryIngester::MESSAGE_KEY . strtolower($messageId));
        $origin = is_string($stored) ? json_decode($stored, true) : null;
        if (!is_array($origin) || empty($origin['queue_id']) || empty($origin['username'])) {
            return null;
        }
        return ['queue_id' => (string)$origin['queue_id'], 'username' => (string)$origin['username']];
    }

    /**
     * Complaint reports often hide the recipient. When they do, fall back to the recipients the original
     * message was delivered to, which is exact for the usual one-recipient relay message.
     *
     * @return list<string>
     */
    private function recipients(?string $recipient, string $queueId): array
    {
        if ($recipient !== null) {
            return [$recipient];
        }
        $stmt = $this->pdo->prepare("SELECT DISTINCT `recipient` FROM `mta_relay_deliveries`
            WHERE `queue_id` = :queue_id AND `status` = 'sent'");
        $stmt->execute([':queue_id' => $queueId]);
        $found = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        return count($found) === 1 ? $found : [];
    }
}
