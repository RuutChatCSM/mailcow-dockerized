<?php

declare(strict_types=1);

namespace Mailcow\MtaRelay;

use PDO;

/**
 * Keeps the Redis copy of mta_relay_suppressions that Postfix's mta-relay-policy service reads.
 *
 * One hash per sender domain, `MTA_RELAY_SUPP:<domain>`, maps recipient => scope: "all" blocks every relay
 * login of that domain, "promotional" blocks only promotional logins. MySQL stays the source of truth;
 * the hashes are rebuilt from it whenever a domain's list is synced, and in full once a day.
 */
final class SuppressionMirror
{
    public const PREFIX = 'MTA_RELAY_SUPP:';
    public const BUILT_KEY = 'MTA_RELAY_SUPP_BUILT';
    private const CHUNK = 1000;

    /** @param \Redis|object $redis anything with del/hMSet/rename */
    public static function syncDomain(PDO $pdo, object $redis, string $domain): void
    {
        $stmt = $pdo->prepare('SELECT `recipient`, `stream` FROM `mta_relay_suppressions` WHERE `sender_domain` = :domain');
        $stmt->execute([':domain' => $domain]);
        $scopes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $scope = ($row['stream'] ?? 'all') === 'promotional' ? 'promotional' : 'all';
            $recipient = strtolower((string)$row['recipient']);
            if (!isset($scopes[$recipient]) || $scope === 'all') {
                $scopes[$recipient] = $scope;
            }
        }

        $key = self::PREFIX . $domain;
        if ($scopes === []) {
            $redis->del($key);
            return;
        }
        // Build aside and swap in, so the policy never reads a half-written list
        $staging = $key . ':staging';
        $redis->del($staging);
        foreach (array_chunk($scopes, self::CHUNK, true) as $chunk) {
            $redis->hMSet($staging, $chunk);
        }
        $redis->rename($staging, $key);
    }

    /** @param \Redis|object $redis */
    public static function rebuildAll(PDO $pdo, object $redis): int
    {
        $domains = $pdo->query('SELECT DISTINCT `sender_domain` FROM `mta_relay_suppressions`')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($domains as $domain) {
            self::syncDomain($pdo, $redis, (string)$domain);
        }
        $redis->setEx(self::BUILT_KEY, 86400, (string)time());
        return count($domains);
    }
}
