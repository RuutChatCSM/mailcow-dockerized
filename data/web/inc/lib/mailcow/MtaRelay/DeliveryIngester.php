<?php

declare(strict_types=1);

namespace Mailcow\MtaRelay;

use PDO;
use PDOException;

/**
 * Moves Postfix log lines from the untrimmed `MTA_RELAY_MAILLOG` Redis list into `mta_relay_deliveries`.
 *
 * syslog-ng LPUSHes every mail log line to the list, so RPOP returns the oldest line first. Only messages
 * submitted by a SASL login are recorded, one row per recipient and final status (sent, bounced, expired).
 * The unique key (queue_id, recipient, status) makes re-reading a line harmless.
 */
final class DeliveryIngester
{
    public const LIST = 'MTA_RELAY_MAILLOG';
    private const QUEUE_KEY = 'MTA_RELAY_Q:';
    private const DEFERRED_KEY = 'MTA_RELAY_DEFERRED:';
    private const MESSAGE_ID_KEY = 'MTA_RELAY_MID_Q:';
    /** Message-ID → {queue_id, username}, so late bounce and complaint reports find their sender */
    public const MESSAGE_KEY = 'MTA_RELAY_MSGID:';
    public const MESSAGE_TTL = 2592000; // 30 days: complaints can arrive weeks after delivery
    private const TTL = 604800; // 7 days, Postfix's default maximal_queue_lifetime is 5
    public const RETENTION_DAYS = 30;

    /** @param \Redis|object $redis anything with rPop/rPush/get/setEx/sAdd/sRem/sMembers/expire/del */
    public function __construct(private PDO $pdo, private object $redis)
    {
    }

    /** @return int recorded rows */
    public function run(int $maxLines = 20000): int
    {
        $recorded = 0;
        for ($i = 0; $i < $maxLines; $i++) {
            $line = $this->redis->rPop(self::LIST);
            if ($line === false || $line === null) {
                break;
            }
            try {
                $recorded += $this->handle((string)$line);
            } catch (PDOException $e) {
                // Keep the line for the next run instead of losing a billable delivery
                $this->redis->rPush(self::LIST, $line);
                throw $e;
            }
        }
        return $recorded;
    }

    public function prune(): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * 86400);
        $stmt = $this->pdo->prepare('DELETE FROM `mta_relay_deliveries` WHERE `logged_at` < :cutoff');
        $stmt->execute([':cutoff' => $cutoff]);
    }

    private function handle(string $line): int
    {
        $entry = json_decode($line, true);
        if (!is_array($entry) || !isset($entry['message'], $entry['program'])) {
            return 0;
        }
        $parsed = DeliveryLogParser::parse((string)$entry['program'], (string)$entry['message']);
        if ($parsed === null) {
            return 0;
        }
        $loggedAt = gmdate('Y-m-d H:i:s', is_numeric($entry['time'] ?? null) ? (int)$entry['time'] : time());
        $queueId = $parsed['queue_id'];

        if ($parsed['type'] === 'sasl') {
            $this->redis->setEx(self::QUEUE_KEY . $queueId, self::TTL, $parsed['username']);
            return 0;
        }

        $username = $this->redis->get(self::QUEUE_KEY . $queueId);
        if (!is_string($username) || $username === '') {
            return 0; // not submitted by a relay login
        }

        if ($parsed['type'] === 'message_id') {
            $messageId = mb_substr($parsed['message_id'], 0, 255);
            $this->redis->setEx(self::MESSAGE_ID_KEY . $queueId, self::TTL, $messageId);
            $this->redis->setEx(self::MESSAGE_KEY . strtolower($messageId), self::MESSAGE_TTL,
                (string)json_encode(['queue_id' => $queueId, 'username' => $username]));
            return 0;
        }

        if ($parsed['type'] === 'expired') {
            $recorded = 0;
            foreach ((array)$this->redis->sMembers(self::DEFERRED_KEY . $queueId) as $recipient) {
                $recorded += $this->insert($queueId, $username, (string)$recipient, 'expired', '4.4.7', null,
                    'message expired in the queue', $loggedAt);
            }
            $this->redis->del(self::DEFERRED_KEY . $queueId);
            return $recorded;
        }

        if ($parsed['status'] === 'deferred') {
            $this->redis->sAdd(self::DEFERRED_KEY . $queueId, $parsed['recipient']);
            $this->redis->expire(self::DEFERRED_KEY . $queueId, self::TTL);
            return 0;
        }

        $this->redis->sRem(self::DEFERRED_KEY . $queueId, $parsed['recipient']);
        return $this->insert($queueId, $username, $parsed['recipient'], $parsed['status'], $parsed['dsn'],
            $parsed['relay'], $parsed['response'], $loggedAt);
    }

    private function insert(string $queueId, string $username, string $recipient, string $status, ?string $dsn,
        ?string $relay, ?string $response, string $loggedAt): int
    {
        $messageId = $this->redis->get(self::MESSAGE_ID_KEY . $queueId);
        return self::record($this->pdo, [
            'queue_id' => $queueId,
            'username' => $username,
            'recipient' => $recipient,
            'status' => $status,
            'dsn' => $dsn,
            'relay' => $relay,
            'response' => $response,
            'message_id' => is_string($messageId) && $messageId !== '' ? $messageId : null,
            'source' => 'log',
            'feedback_type' => null,
            'logged_at' => $loggedAt,
        ]);
    }

    /**
     * One result row; repeats of the same (queue_id, recipient, status) are ignored.
     *
     * @param array<string, string|null> $row
     */
    public static function record(PDO $pdo, array $row): int
    {
        $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $stmt = $pdo->prepare("$ignore INTO `mta_relay_deliveries`
          (`queue_id`, `sasl_username`, `recipient`, `status`, `dsn`, `relay`, `response`, `message_id`, `source`,
           `feedback_type`, `logged_at`)
          VALUES (:queue_id, :username, :recipient, :status, :dsn, :relay, :response, :message_id, :source,
           :feedback_type, :logged_at)");
        $stmt->execute([
            ':queue_id' => $row['queue_id'],
            ':username' => mb_substr((string)$row['username'], 0, 255),
            ':recipient' => mb_substr((string)$row['recipient'], 0, 320),
            ':status' => $row['status'],
            ':dsn' => $row['dsn'],
            ':relay' => $row['relay'] === null ? null : mb_substr((string)$row['relay'], 0, 255),
            ':response' => $row['response'] === null ? null : mb_substr((string)$row['response'], 0, 500),
            ':message_id' => $row['message_id'] === null ? null : mb_substr((string)$row['message_id'], 0, 255),
            ':source' => $row['source'],
            ':feedback_type' => $row['feedback_type'],
            ':logged_at' => $row['logged_at'],
        ]);
        return $stmt->rowCount();
    }

    /**
     * Rows after a cursor for the relay API, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function page(PDO $pdo, int $afterId, int $limit): array
    {
        $limit = max(1, min(1000, $limit));
        $stmt = $pdo->prepare('SELECT `id`, `queue_id`, `sasl_username`, `recipient`, `status`, `dsn`, `relay`,
            `response`, `message_id`, `source`, `feedback_type`, `logged_at` FROM `mta_relay_deliveries`
            WHERE `id` > :after ORDER BY `id` ASC LIMIT ' . $limit);
        $stmt->execute([':after' => max(0, $afterId)]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['id'] = (int)$row['id'];
            $row['logged_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($row['logged_at'] . ' UTC'));
            $rows[] = $row;
        }
        return $rows;
    }
}
