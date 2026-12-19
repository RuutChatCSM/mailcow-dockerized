<?php
function mta_relay_suppressions($_action, $_data = null) {
  global $pdo, $redis;
  if ($_SESSION['mailcow_cc_role'] != "admin") {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'access_denied');
    return false;
  }
  if ($_action !== 'sync' || !is_array($_data)) {
    return false;
  }

  $domain = $_data['domain'] ?? '';
  $domain = is_array($domain) ? (string)($domain[0] ?? '') : (string)$domain;
  $domain = idn_to_ascii(strtolower(trim($domain)), 0, INTL_IDNA_VARIANT_UTS46);
  if (!$domain || !is_valid_domain_name($domain)) {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'domain_invalid');
    return false;
  }
  $stmt = $pdo->prepare("SELECT 1 FROM `domain` WHERE `domain` = :domain");
  $stmt->execute(array(':domain' => $domain));
  if (!$stmt->fetchColumn()) {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => array('domain_not_found', htmlspecialchars($domain)));
    return false;
  }

  $input = $_data['suppressions'] ?? null;
  if (!is_array($input) || count($input) > 100000) {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'invalid_request');
    return false;
  }
  $allowed_reasons = array('bounce', 'complaint', 'unsubscribe', 'manual');
  $clean = array();
  foreach ($input as $entry) {
    if (!is_array($entry)) {
      $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'invalid_request');
      return false;
    }
    $recipient = strtolower(trim((string)($entry['recipient'] ?? '')));
    $reason = trim((string)($entry['reason'] ?? ''));
    $source_id = trim((string)($entry['source_id'] ?? ''));
    // "all" blocks every relay login of the domain; "promotional" only its promotional logins
    $stream = trim((string)($entry['stream'] ?? 'all'));
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 320
      || !in_array($reason, $allowed_reasons, true) || $source_id === '' || strlen($source_id) > 255
      || !in_array($stream, array('all', 'promotional'), true) || isset($clean[$recipient . '|' . $stream])) {
      $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'invalid_request');
      return false;
    }
    $clean[$recipient . '|' . $stream] = array($recipient, $reason, $source_id, $stream);
  }

  try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("DELETE FROM `mta_relay_suppressions` WHERE `sender_domain` = :domain");
    $stmt->execute(array(':domain' => $domain));
    $stmt = $pdo->prepare("INSERT INTO `mta_relay_suppressions`
      (`sender_domain`, `recipient`, `reason`, `stream`, `source_id`)
      VALUES (:domain, :recipient, :reason, :stream, :source_id)");
    foreach ($clean as $row) {
      $stmt->execute(array(
        ':domain' => $domain,
        ':recipient' => $row[0],
        ':reason' => $row[1],
        ':stream' => $row[3],
        ':source_id' => $row[2]
      ));
    }
    $pdo->commit();
    try {
      \Mailcow\MtaRelay\SuppressionMirror::syncDomain($pdo, $redis, $domain);
    }
    catch (Exception $e) {
      // MySQL holds the list; the daily rebuild in the relay cron brings Redis back in step
    }
    $_SESSION['return'][] = array('type' => 'success', 'log' => array(__FUNCTION__, $_action, $domain), 'msg' => array('object_modified', htmlspecialchars($domain)));
    return true;
  }
  catch (PDOException $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action, $domain), 'msg' => array('mysql_error', $e->getMessage()));
    return false;
  }
}

function mta_relay_deliveries($_after_id, $_limit) {
  global $pdo;
  if ($_SESSION['mailcow_cc_role'] != "admin") {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__), 'msg' => 'access_denied');
    return false;
  }
  $after_id = (ctype_digit((string)$_after_id)) ? (int)$_after_id : 0;
  $limit = (ctype_digit((string)$_limit)) ? (int)$_limit : 500;
  return \Mailcow\MtaRelay\DeliveryIngester::page($pdo, $after_id, $limit);
}

/**
 * Relay return paths: mail from `domain` leaves with envelope sender bounce@`bounce_domain`, and mail that
 * arrives for `bounce_domain` (bounces, and complaints when it is a feedback-loop domain with no sender
 * domain) goes to the mta-relay-feedback pipe.
 */
function mta_relay_return_paths($_action, $_data = null) {
  global $pdo;
  if ($_SESSION['mailcow_cc_role'] != "admin") {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'access_denied');
    return false;
  }
  if (!in_array($_action, array('set', 'delete'), true) || !is_array($_data)) {
    return false;
  }
  $normalise = function ($value) {
    $value = strtolower(trim((string)$value));
    if ($value === '') {
      return '';
    }
    $ascii = idn_to_ascii($value, 0, INTL_IDNA_VARIANT_UTS46);
    return ($ascii && is_valid_domain_name($ascii)) ? $ascii : false;
  };
  $domain = $normalise($_data['domain'] ?? '');
  $bounce_domain = $normalise($_data['bounce_domain'] ?? '');
  if ($domain === false || $bounce_domain === false || ($domain === '' && $bounce_domain === '')) {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'domain_invalid');
    return false;
  }

  try {
    if ($_action === 'delete') {
      // Either name works: the customer domain or its bounce domain
      $value = $domain !== '' ? $domain : $bounce_domain;
      $stmt = $pdo->prepare("DELETE FROM `mta_relay_return_paths` WHERE `sender_domain` = :value OR `bounce_domain` = :value2");
      $stmt->execute(array(':value' => $value, ':value2' => $value));
      $_SESSION['return'][] = array('type' => 'success', 'log' => array(__FUNCTION__, $_action, $domain ?: $bounce_domain), 'msg' => array('object_modified', htmlspecialchars($domain ?: $bounce_domain)));
      return true;
    }

    if ($bounce_domain === '') {
      $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'domain_invalid');
      return false;
    }
    if ($domain !== '') {
      $stmt = $pdo->prepare("SELECT 1 FROM `domain` WHERE `domain` = :domain");
      $stmt->execute(array(':domain' => $domain));
      if (!$stmt->fetchColumn()) {
        $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => array('domain_not_found', htmlspecialchars($domain)));
        return false;
      }
    }
    // A bounce domain must never be a real mail domain here, or its mail would be swallowed by the pipe
    $stmt = $pdo->prepare("SELECT 1 FROM `domain` WHERE `domain` = :bounce
      UNION SELECT 1 FROM `alias_domain` WHERE `alias_domain` = :bounce2");
    $stmt->execute(array(':bounce' => $bounce_domain, ':bounce2' => $bounce_domain));
    if ($stmt->fetchColumn()) {
      $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => array('domain_exists', htmlspecialchars($bounce_domain)));
      return false;
    }
    $active = (isset($_data['active']) && in_array((string)$_data['active'], array('0', 'false'), true)) ? 0 : 1;
    $pdo->beginTransaction();
    if ($domain !== '') {
      $stmt = $pdo->prepare("DELETE FROM `mta_relay_return_paths` WHERE `sender_domain` = :domain OR `bounce_domain` = :bounce");
      $stmt->execute(array(':domain' => $domain, ':bounce' => $bounce_domain));
    } else {
      $stmt = $pdo->prepare("DELETE FROM `mta_relay_return_paths` WHERE `bounce_domain` = :bounce");
      $stmt->execute(array(':bounce' => $bounce_domain));
    }
    $stmt = $pdo->prepare("INSERT INTO `mta_relay_return_paths` (`sender_domain`, `bounce_domain`, `active`)
      VALUES (:domain, :bounce, :active)");
    $stmt->execute(array(':domain' => $domain !== '' ? $domain : null, ':bounce' => $bounce_domain, ':active' => $active));
    $pdo->commit();
    $_SESSION['return'][] = array('type' => 'success', 'log' => array(__FUNCTION__, $_action, $domain ?: $bounce_domain), 'msg' => array('object_modified', htmlspecialchars($domain ?: $bounce_domain)));
    return true;
  }
  catch (PDOException $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => array('mysql_error', $e->getMessage()));
    return false;
  }
}

function mta_relay_return_path_list() {
  global $pdo;
  if ($_SESSION['mailcow_cc_role'] != "admin") {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__), 'msg' => 'access_denied');
    return false;
  }
  $rows = $pdo->query("SELECT `sender_domain`, `bounce_domain`, `active` FROM `mta_relay_return_paths` ORDER BY `bounce_domain`")
    ->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$row) {
    $row['active'] = (int)$row['active'];
  }
  return $rows;
}
