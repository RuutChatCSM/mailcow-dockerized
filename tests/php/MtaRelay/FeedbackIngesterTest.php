<?php

declare(strict_types=1);

namespace Mailcow\Tests\MtaRelay;

require_once __DIR__ . '/DeliveryIngesterTest.php';

use Mailcow\MtaRelay\DeliveryIngester;
use Mailcow\MtaRelay\FeedbackIngester;
use Mailcow\MtaRelay\FeedbackParser;
use Mailcow\MtaRelay\SuppressionMirror;
use PDO;
use PHPUnit\Framework\TestCase;

final class FeedbackIngesterTest extends TestCase
{
    private const USER = 'relay-p-0a1b2c3d4e5f60718293@relay-login.example.net';

    private PDO $pdo;
    private FakeRedis $redis;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE mta_relay_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue_id TEXT NOT NULL, sasl_username TEXT NOT NULL, recipient TEXT NOT NULL, status TEXT NOT NULL,
            dsn TEXT, relay TEXT, response TEXT, message_id TEXT, source TEXT NOT NULL DEFAULT \'log\',
            feedback_type TEXT, logged_at TEXT NOT NULL, UNIQUE (queue_id, recipient, status))');
        $this->pdo->exec('CREATE TABLE mta_relay_suppressions (id INTEGER PRIMARY KEY AUTOINCREMENT,
            sender_domain TEXT NOT NULL, recipient TEXT NOT NULL, reason TEXT NOT NULL,
            stream TEXT NOT NULL DEFAULT \'all\', source_id TEXT NOT NULL DEFAULT \'\')');
        $this->redis = new FakeRedis();
        $this->redis->lists[DeliveryIngester::LIST] = [];
        $this->redis->lists[FeedbackIngester::LIST] = [];
        $this->redis->lists[FeedbackIngester::FAILED_LIST] = [];
    }

    private function log(string $program, string $message): void
    {
        $this->redis->lPush(DeliveryIngester::LIST, json_encode([
            'time' => '1797670800', 'priority' => 'info', 'program' => $program, 'message' => $message,
        ]));
    }

    private function sendRelayed(string $queueId, string $messageId, string $recipient): void
    {
        $this->log('postfix/submission/smtpd', $queueId . ': client=app[203.0.113.7], sasl_method=PLAIN, sasl_username=' . self::USER);
        $this->log('postfix/cleanup', $queueId . ': message-id=<' . $messageId . '>');
        $this->log('postfix/smtp', $queueId . ': to=<' . $recipient . '>, relay=mx[1.1.1.1]:25, delay=1, dsn=2.0.0, status=sent (250 ok)');
    }

    private static function dsn(string $recipient, string $action, string $status, string $messageId): string
    {
        return "From: MAILER-DAEMON@mx.example.net\r\n"
            . "To: bounce@rm-bounce.shop.example\r\n"
            . "Subject: Undelivered Mail Returned to Sender\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/report; report-type=delivery-status;\r\n\tboundary=\"B1\"\r\n"
            . "\r\n"
            . "--B1\r\nContent-Type: text/plain\r\n\r\nYour message could not be delivered.\r\n"
            . "--B1\r\nContent-Type: message/delivery-status\r\n\r\n"
            . "Reporting-MTA: dns; mx.example.net\r\nArrival-Date: Sat, 19 Dec 2026 20:00:00 +0000\r\n\r\n"
            . "Final-Recipient: rfc822; " . $recipient . "\r\nOriginal-Recipient: rfc822;" . $recipient . "\r\n"
            . "Action: " . $action . "\r\nStatus: " . $status . "\r\n"
            . "Diagnostic-Code: smtp; 550 5.1.1 <" . $recipient . ">: Recipient address rejected:\r\n    User unknown\r\n"
            . "\r\n"
            . "--B1\r\nContent-Type: text/rfc822-headers\r\n\r\n"
            . "From: App <app@shop.example>\r\nTo: " . $recipient . "\r\nMessage-ID: <" . $messageId . ">\r\nSubject: Hi\r\n"
            . "--B1--\r\n";
    }

    private static function arf(string $messageId, ?string $recipient): string
    {
        $report = base64_encode("Feedback-Type: abuse\r\nUser-Agent: Yahoo!-Mail-Feedback/2.0\r\nVersion: 1\r\n"
            . ($recipient === null ? '' : "Original-Rcpt-To: " . $recipient . "\r\n")
            . "Source-IP: 152.53.124.191\r\n");
        return "From: feedbackloop@yahoo.example\r\nTo: fbl@fbl.mail.example\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: multipart/report; report-type=feedback-report; boundary=AR\r\n\r\n"
            . "--AR\r\nContent-Type: text/plain\r\n\r\nThis is an email abuse report.\r\n"
            . "--AR\r\nContent-Type: message/feedback-report\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $report . "\r\n"
            . "--AR\r\nContent-Type: message/rfc822\r\n\r\n"
            . "From: App <app@shop.example>\r\nTo: redacted@yahoo.example\r\nMessage-ID: <" . $messageId . ">\r\n"
            . "Subject: Sale\r\n\r\nBody\r\n--AR--\r\n";
    }

    private function rows(): array
    {
        return $this->pdo->query('SELECT queue_id, sasl_username, recipient, status, dsn, message_id, source, feedback_type
            FROM mta_relay_deliveries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testParsesADelayedBounceReport(): void
    {
        $events = FeedbackParser::parse(self::dsn('gone@example.net', 'failed', '5.1.1', 'abc.123@shop.example'));

        $this->assertCount(1, $events);
        $this->assertSame('bounced', $events[0]['type']);
        $this->assertSame('gone@example.net', $events[0]['recipient']);
        $this->assertSame('5.1.1', $events[0]['status']);
        $this->assertSame('abc.123@shop.example', $events[0]['message_id']);
        $this->assertStringContainsString('User unknown', (string)$events[0]['diagnostic']);
    }

    public function testDelayWarningsAreNotResults(): void
    {
        $this->assertSame([], FeedbackParser::parse(self::dsn('slow@example.net', 'delayed', '4.4.7', 'm@shop.example')));
        $this->assertSame([], FeedbackParser::parse("From: someone@example.net\r\nSubject: out of office\r\n\r\nAway"));
    }

    public function testParsesAComplaintReport(): void
    {
        $events = FeedbackParser::parse(self::arf('promo.9@shop.example', 'reader@yahoo.example'));

        $this->assertSame([[
            'type' => 'complained', 'recipient' => 'reader@yahoo.example', 'status' => null, 'diagnostic' => null,
            'message_id' => 'promo.9@shop.example', 'feedback_type' => 'abuse',
        ]], $events);
    }

    public function testRecordsABounceAgainstTheLoginThatSentTheMessage(): void
    {
        $this->sendRelayed('DDDDD4', 'abc.123@shop.example', 'gone@example.net');
        (new DeliveryIngester($this->pdo, $this->redis))->run();
        $this->redis->lPush(FeedbackIngester::LIST, self::dsn('gone@example.net', 'failed', '5.1.1', 'abc.123@shop.example'));

        $this->assertSame(1, (new FeedbackIngester($this->pdo, $this->redis))->run());

        $rows = $this->rows();
        $this->assertSame(['DDDDD4', self::USER, 'gone@example.net', 'sent', '2.0.0', 'abc.123@shop.example', 'log', null],
            array_values($rows[0]));
        $this->assertSame(['DDDDD4', self::USER, 'gone@example.net', 'bounced', '5.1.1', 'abc.123@shop.example', 'feedback', null],
            array_values($rows[1]));
    }

    public function testAComplaintWithoutARecipientUsesTheOriginalDelivery(): void
    {
        $this->sendRelayed('EEEEE5', 'promo.9@shop.example', 'reader@yahoo.example');
        (new DeliveryIngester($this->pdo, $this->redis))->run();
        $this->redis->lPush(FeedbackIngester::LIST, self::arf('promo.9@shop.example', null));

        $this->assertSame(1, (new FeedbackIngester($this->pdo, $this->redis))->run());
        $this->assertSame(['EEEEE5', self::USER, 'reader@yahoo.example', 'complained', null, 'promo.9@shop.example', 'feedback', 'abuse'],
            array_values($this->rows()[1]));
    }

    public function testReportsForUnknownMessagesAreSetAside(): void
    {
        $this->redis->lPush(FeedbackIngester::LIST, self::dsn('x@example.net', 'failed', '5.1.1', 'not-ours@elsewhere.example'));

        $this->assertSame(0, (new FeedbackIngester($this->pdo, $this->redis))->run());
        $this->assertSame([], $this->rows());
        $this->assertCount(1, $this->redis->lists[FeedbackIngester::FAILED_LIST]);
    }

    public function testTheSameReportTwiceIsRecordedOnce(): void
    {
        $this->sendRelayed('FFFFF6', 'twice@shop.example', 'gone@example.net');
        (new DeliveryIngester($this->pdo, $this->redis))->run();
        $report = self::dsn('gone@example.net', 'failed', '5.1.1', 'twice@shop.example');
        $this->redis->lPush(FeedbackIngester::LIST, $report);
        $this->redis->lPush(FeedbackIngester::LIST, $report);

        $this->assertSame(1, (new FeedbackIngester($this->pdo, $this->redis))->run());
    }

    public function testMirrorsSuppressionsWithTheirScope(): void
    {
        $insert = $this->pdo->prepare('INSERT INTO mta_relay_suppressions (sender_domain, recipient, reason, stream) VALUES (?, ?, ?, ?)');
        $insert->execute(['shop.example', 'gone@example.net', 'bounce', 'all']);
        $insert->execute(['shop.example', 'Promo@Example.net', 'unsubscribe', 'promotional']);
        $insert->execute(['shop.example', 'both@example.net', 'unsubscribe', 'promotional']);
        $insert->execute(['shop.example', 'both@example.net', 'complaint', 'all']);
        $insert->execute(['other.example', 'gone@example.net', 'manual', 'all']);

        $this->assertSame(2, SuppressionMirror::rebuildAll($this->pdo, $this->redis));

        $this->assertSame([
            'gone@example.net' => 'all', 'promo@example.net' => 'promotional', 'both@example.net' => 'all',
        ], $this->redis->hashes[SuppressionMirror::PREFIX . 'shop.example']);
        $this->assertSame(['gone@example.net' => 'all'], $this->redis->hashes[SuppressionMirror::PREFIX . 'other.example']);

        $this->pdo->exec("DELETE FROM mta_relay_suppressions WHERE sender_domain = 'other.example'");
        SuppressionMirror::syncDomain($this->pdo, $this->redis, 'other.example');
        $this->assertArrayNotHasKey(SuppressionMirror::PREFIX . 'other.example', $this->redis->hashes);
    }
}
