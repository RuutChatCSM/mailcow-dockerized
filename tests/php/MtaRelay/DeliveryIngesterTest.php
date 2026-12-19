<?php

declare(strict_types=1);

namespace Mailcow\Tests\MtaRelay;

use Mailcow\MtaRelay\DeliveryIngester;
use Mailcow\MtaRelay\DeliveryLogParser;
use PDO;
use PHPUnit\Framework\TestCase;

final class FakeRedis
{
    public array $lists = [];
    public array $keys = [];
    public array $sets = [];

    public function lPush(string $key, string $value): int
    {
        array_unshift($this->lists[$key], $value);
        return count($this->lists[$key]);
    }

    public function rPop(string $key): string|false
    {
        if (empty($this->lists[$key])) {
            return false;
        }
        return array_pop($this->lists[$key]);
    }

    public function rPush(string $key, string $value): int
    {
        $this->lists[$key][] = $value;
        return count($this->lists[$key]);
    }

    public function get(string $key): string|false
    {
        return $this->keys[$key] ?? false;
    }

    public function setEx(string $key, int $ttl, string $value): bool
    {
        $this->keys[$key] = $value;
        return true;
    }

    public function sAdd(string $key, string $member): int
    {
        $this->sets[$key][$member] = true;
        return 1;
    }

    public function sRem(string $key, string $member): int
    {
        unset($this->sets[$key][$member]);
        return 1;
    }

    public function sMembers(string $key): array
    {
        return array_keys($this->sets[$key] ?? []);
    }

    public function expire(string $key, int $ttl): bool
    {
        return true;
    }

    public function del(string $key): int
    {
        unset($this->sets[$key], $this->keys[$key], $this->hashes[$key]);
        return 1;
    }

    public array $hashes = [];

    public function lTrim(string $key, int $start, int $stop): bool
    {
        $this->lists[$key] = array_slice($this->lists[$key] ?? [], $start, $stop - $start + 1);
        return true;
    }

    public function hMSet(string $key, array $values): bool
    {
        $this->hashes[$key] = array_merge($this->hashes[$key] ?? [], $values);
        return true;
    }

    public function rename(string $from, string $to): bool
    {
        $this->hashes[$to] = $this->hashes[$from] ?? [];
        unset($this->hashes[$from]);
        return true;
    }

    public function exists(string $key): int
    {
        return isset($this->keys[$key]) || isset($this->hashes[$key]) ? 1 : 0;
    }
}

class DeliveryIngesterTest extends TestCase
{
    private const USER = 'relay-t-0a1b2c3d4e5f60718293@relay-login.example.net';

    private PDO $pdo;
    private FakeRedis $redis;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE mta_relay_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue_id TEXT NOT NULL, sasl_username TEXT NOT NULL, recipient TEXT NOT NULL, status TEXT NOT NULL,
            dsn TEXT, relay TEXT, response TEXT, message_id TEXT, source TEXT NOT NULL DEFAULT \'log\',
            feedback_type TEXT, logged_at TEXT NOT NULL, UNIQUE (queue_id, recipient, status))');
        $this->redis = new FakeRedis();
        $this->redis->lists[DeliveryIngester::LIST] = [];
    }

    private function log(string $program, string $message, int $time = 1797670800): void
    {
        $this->redis->lPush(DeliveryIngester::LIST, json_encode([
            'time' => (string)$time, 'priority' => 'info', 'program' => $program, 'message' => $message,
        ]));
    }

    private function rows(): array
    {
        return $this->pdo->query('SELECT queue_id, sasl_username, recipient, status, dsn FROM mta_relay_deliveries ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testParsesSaslAcceptance(): void
    {
        $this->assertSame(
            ['type' => 'sasl', 'queue_id' => '4bH9xQ1vVzz4wC5', 'username' => self::USER],
            DeliveryLogParser::parse('postfix/submission/smtpd',
                '4bH9xQ1vVzz4wC5: client=app.example[203.0.113.7], sasl_method=PLAIN, sasl_username=' . strtoupper(self::USER))
        );
    }

    public function testParsesADeliveryThroughTheSesRelayTransport(): void
    {
        $parsed = DeliveryLogParser::parse('postfix/mta-ses-transactional/smtp',
            '4bH9xQ1vVzz4wC5: to=<Customer@Example.net>, relay=email-smtp.us-east-1.amazonaws.com[3.3.3.3]:587, '
            . 'delay=0.9, delays=0.1/0/0.4/0.4, dsn=2.0.0, status=sent (250 Ok 0100018c-abc)');

        $this->assertSame('delivery', $parsed['type']);
        $this->assertSame('customer@example.net', $parsed['recipient']);
        $this->assertSame('sent', $parsed['status']);
        $this->assertSame('2.0.0', $parsed['dsn']);
        $this->assertSame('250 Ok 0100018c-abc', $parsed['response']);
        $this->assertSame('email-smtp.us-east-1.amazonaws.com[3.3.3.3]:587', $parsed['relay']);
    }

    public function testIgnoresUnrelatedLines(): void
    {
        $this->assertNull(DeliveryLogParser::parse('postfix/smtpd', 'connect from unknown[198.51.100.1]'));
        $this->assertNull(DeliveryLogParser::parse('postfix/smtpd',
            'NOQUEUE: reject: RCPT from x[1.2.3.4]: 554 5.7.1 <a@b.example>: Recipient address rejected; to=<a@b.example>'));
        $this->assertNull(DeliveryLogParser::parse('postfix/smtp', 'garbage'));
    }

    public function testParsesTheMessageIdThatCleanupLogs(): void
    {
        $this->assertSame(['type' => 'message_id', 'queue_id' => '4bH9xQ1vVzz4wC5', 'message_id' => 'x@y'],
            DeliveryLogParser::parse('postfix/cleanup', '4bH9xQ1vVzz4wC5: message-id=<x@y>'));
    }

    public function testRecordsFinalResultsForRelayLoginsOnly(): void
    {
        $this->log('postfix/submission/smtpd', 'AAAAA1: client=app[203.0.113.7], sasl_method=PLAIN, sasl_username=' . self::USER);
        $this->log('postfix/smtp', 'AAAAA1: to=<one@example.net>, relay=mx[1.1.1.1]:25, delay=1, dsn=2.0.0, status=sent (250 ok)');
        $this->log('postfix/smtp', 'AAAAA1: to=<two@example.net>, relay=mx[1.1.1.1]:25, delay=1, dsn=5.1.1, status=bounced (550 no such user)');
        $this->log('postfix/smtpd', 'BBBBB2: client=mx.other[198.51.100.2]');
        $this->log('postfix/lmtp', 'BBBBB2: to=<inbox@local.example>, relay=dovecot, delay=1, dsn=2.0.0, status=sent (250 saved)');

        $ingester = new DeliveryIngester($this->pdo, $this->redis);
        $this->assertSame(2, $ingester->run());

        $this->assertSame([
            ['queue_id' => 'AAAAA1', 'sasl_username' => self::USER, 'recipient' => 'one@example.net', 'status' => 'sent', 'dsn' => '2.0.0'],
            ['queue_id' => 'AAAAA1', 'sasl_username' => self::USER, 'recipient' => 'two@example.net', 'status' => 'bounced', 'dsn' => '5.1.1'],
        ], $this->rows());
    }

    public function testDeferralsAreNotFinalAndExpiryClosesThem(): void
    {
        $this->log('postfix/submission/smtpd', 'CCCCC3: client=app[203.0.113.7], sasl_method=PLAIN, sasl_username=' . self::USER);
        $this->log('postfix/smtp', 'CCCCC3: to=<later@example.net>, relay=mx[1.1.1.1]:25, delay=1, dsn=4.2.0, status=deferred (451 try later)');
        $this->log('postfix/smtp', 'CCCCC3: to=<gone@example.net>, relay=mx[1.1.1.1]:25, delay=1, dsn=4.2.0, status=deferred (451 try later)');
        $this->log('postfix/smtp', 'CCCCC3: to=<later@example.net>, relay=mx[1.1.1.1]:25, delay=9, dsn=2.0.0, status=sent (250 ok)');
        $this->log('postfix/qmgr', 'CCCCC3: from=<app@sender.example>, status=expired, returned to sender');

        (new DeliveryIngester($this->pdo, $this->redis))->run();

        $this->assertSame([
            ['queue_id' => 'CCCCC3', 'sasl_username' => self::USER, 'recipient' => 'later@example.net', 'status' => 'sent', 'dsn' => '2.0.0'],
            ['queue_id' => 'CCCCC3', 'sasl_username' => self::USER, 'recipient' => 'gone@example.net', 'status' => 'expired', 'dsn' => '4.4.7'],
        ], $this->rows());
    }

    public function testReadingTheSameLineTwiceRecordsItOnce(): void
    {
        $this->log('postfix/submission/smtpd', 'DDDDD4: client=app[203.0.113.7], sasl_method=PLAIN, sasl_username=' . self::USER);
        $sent = 'DDDDD4: to=<one@example.net>, relay=mx[1.1.1.1]:25, delay=1, dsn=2.0.0, status=sent (250 ok)';
        $this->log('postfix/smtp', $sent);
        $this->log('postfix/smtp', $sent);
        $this->redis->lPush(DeliveryIngester::LIST, 'not json');

        $this->assertSame(1, (new DeliveryIngester($this->pdo, $this->redis))->run());
        $this->assertCount(1, $this->rows());
    }

    public function testPagesAfterACursorOldestFirst(): void
    {
        $this->log('postfix/submission/smtpd', 'EEEEE5: client=app[203.0.113.7], sasl_method=PLAIN, sasl_username=' . self::USER);
        foreach (['a', 'b', 'c'] as $local) {
            $this->log('postfix/smtp', "EEEEE5: to=<$local@example.net>, relay=mx[1.1.1.1]:25, delay=1, dsn=2.0.0, status=sent (250 ok)");
        }
        (new DeliveryIngester($this->pdo, $this->redis))->run();

        $first = DeliveryIngester::page($this->pdo, 0, 2);
        $this->assertSame(['a@example.net', 'b@example.net'], array_column($first, 'recipient'));
        $this->assertSame('2026-12-19T09:00:00Z', $first[0]['logged_at']);

        $next = DeliveryIngester::page($this->pdo, $first[1]['id'], 1000);
        $this->assertSame(['c@example.net'], array_column($next, 'recipient'));
    }
}
