<?php
function mta_relay_suppressions($_action, $_data = null) {
  global $pdo;
  if ($_SESSION['mailcow_cc_role'] != "admin") {
    $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'access_denied');
    return false;
  }
  if ($_action !== 'sync' || !is_array($_data)) {
    return false;
  }

  $domain = idn_to_ascii(strtolower(trim((string)($_data['domain'] ?? ''))), 0, INTL_IDNA_VARIANT_UTS46);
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
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 320
      || !in_array($reason, $allowed_reasons, true) || $source_id === '' || strlen($source_id) > 255
      || isset($clean[$recipient])) {
      $_SESSION['return'][] = array('type' => 'danger', 'log' => array(__FUNCTION__, $_action), 'msg' => 'invalid_request');
      return false;
    }
    $clean[$recipient] = array($recipient, $reason, $source_id);
  }

  try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("DELETE FROM `mta_relay_suppressions` WHERE `sender_domain` = :domain");
    $stmt->execute(array(':domain' => $domain));
    $stmt = $pdo->prepare("INSERT INTO `mta_relay_suppressions`
      (`sender_domain`, `recipient`, `reason`, `source_id`) VALUES (:domain, :recipient, :reason, :source_id)");
    foreach ($clean as $row) {
      $stmt->execute(array(
        ':domain' => $domain,
        ':recipient' => $row[0],
        ':reason' => $row[1],
        ':source_id' => $row[2]
      ));
    }
    $pdo->commit();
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
