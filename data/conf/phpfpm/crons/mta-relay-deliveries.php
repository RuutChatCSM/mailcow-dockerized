<?php

// Every minute: move relay delivery results (MTA_RELAY_MAILLOG) and bounce/complaint reports
// (MTA_RELAY_FEEDBACK) from Redis into mta_relay_deliveries,
// which Ruut Mail reads through GET /api/v1/get/mta-relay-deliveries/{after_id}/{limit}.

require_once(__DIR__ . '/../web/inc/vars.inc.php');
if (file_exists(__DIR__ . '/../web/inc/vars.local.inc.php')) {
  include_once(__DIR__ . '/../web/inc/vars.local.inc.php');
}
require_once __DIR__ . '/../web/inc/lib/vendor/autoload.php';

$dsn = $database_type . ":unix_socket=" . $database_sock . ";dbname=" . $database_name;
$opt = [
  PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  PDO::ATTR_EMULATE_PREPARES   => false,
];
try {
  $pdo = new PDO($dsn, $database_user, $database_pass, $opt);
} catch (PDOException $e) {
  fwrite(STDERR, "DB connect failed: " . $e->getMessage() . "\n");
  exit(1);
}

$redis = new Redis();
try {
  if (!empty(getenv('REDIS_SLAVEOF_IP'))) {
    $redis->connect(getenv('REDIS_SLAVEOF_IP'), getenv('REDIS_SLAVEOF_PORT'));
  } else {
    $redis->connect('redis-mailcow', 6379);
  }
  $redis->auth(getenv("REDISPASS"));
} catch (Exception $e) {
  fwrite(STDERR, "Redis connect failed: " . $e->getMessage() . "\n");
  exit(1);
}

function logMsg($priority, $message, $task = "MTA relay deliveries") {
  global $redis;
  $redis->lPush('CRON_LOG', json_encode(array(
    "time" => time(),
    "priority" => $priority,
    "task" => $task,
    "message" => $message,
  )));
}

// One run at a time, released when the process ends
$lock = fopen('/tmp/mta-relay-deliveries.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
  exit(0);
}

$ingester = new \Mailcow\MtaRelay\DeliveryIngester($pdo, $redis);
$feedback = new \Mailcow\MtaRelay\FeedbackIngester($pdo, $redis);
try {
  // Log lines first, so a report about a message is never read before the message's own Message-ID
  $recorded = $ingester->run();
  $recorded += $feedback->run();
  if ((int)date('i') === 0) {
    $ingester->prune();
  }
  // Rebuild the Redis copy of relay suppressions daily, and whenever Redis has lost it
  if (!$redis->exists(\Mailcow\MtaRelay\SuppressionMirror::BUILT_KEY)) {
    \Mailcow\MtaRelay\SuppressionMirror::rebuildAll($pdo, $redis);
  }
  if ($recorded > 0) {
    logMsg("info", "Recorded " . $recorded . " relay delivery results");
  }
} catch (PDOException $e) {
  logMsg("err", "Recording relay deliveries failed: " . $e->getMessage());
  exit(1);
}
