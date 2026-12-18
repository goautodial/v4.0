<?php

declare(strict_types=1);

/** Campaigns API - Add a new Campaign */
/**
 * Generates action circle buttons for different pages/module
 * @param goUser
 * @param goPass
 * @param goAction
 * @param responsetype
 * @param campaign_id
 */

// Security issue #10094 reported by Muhammad Subhan: https://goautodial.org/issues/10094
require_once(__DIR__ . '/SessionHandler.php');
$session_class = new \creamy\SessionHandler();

if (empty($_SESSION['username']) || empty($_SESSION['userid']) || !isset($_SESSION['user']) || !is_string($_SESSION['user']) || $_SESSION['user'] === '' || !isset($_SESSION['usergroup']) || !is_string($_SESSION['usergroup']) || $_SESSION['usergroup'] === '') {
	http_response_code(401);
	exit;
}

$requestedUser = $_POST['user'] ?? '';
if (!is_string($requestedUser) || $requestedUser === '') {
	http_response_code(400);
	exit;
}
if (($_SESSION['userrole'] ?? null) !== CRM_DEFAULTS_USER_ROLE_ADMIN && $requestedUser !== $_SESSION['user']) {
	http_response_code(403);
	exit;
}

require_once(__DIR__ . '/goCRMAPISettings.php');

$url = gourl."/goUsers/goAPI.php"; #URL to GoAutoDial API. (required)
$postfields["goUser"] = goUser; #Username goes here. (required)
$postfields["goPass"] = goPass; #Password goes here. (required)
$postfields["goAction"] = "goGetUserInfo"; #action performed by the [[API:Functions]]. (required)
$postfields["responsetype"] = responsetype; #json. (required)
$postfields["user"] = $requestedUser; #User ID (required)

$postfields["log_user"] = $_SESSION['user'];
$postfields["log_group"] = $_SESSION['usergroup'];
$postfields["log_ip"] = $_SERVER['REMOTE_ADDR'];
$postfields["session_user"] = $_SESSION['user'];

$ch = curl_init();
if ($ch === false) {
	http_response_code(502);
	exit;
}
curl_setopt($ch, CURLOPT_URL, $url);
// curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_TIMEOUT, 100);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, $postfields);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
$data = curl_exec($ch);
curl_close($ch);
if ($data === false) {
	http_response_code(502);
	exit;
}

$response = json_decode($data);
if (json_last_error() !== JSON_ERROR_NONE) {
	http_response_code(502);
	exit;
}

$redactCredentials = function (&$value) use (&$redactCredentials) {
	if (is_object($value)) {
		foreach ($value as $field => &$child) {
			if (preg_match('/(^|_)(pass|password|passwd|pwd|hash|secret|token|credential|credentials|api_key|private_key|ha1|ha1b)($|_)/i', (string) $field)) {
				unset($value->$field);
			} else {
				$redactCredentials($child);
			}
		}
		unset($child);
	} elseif (is_array($value)) {
		foreach ($value as &$child) {
			$redactCredentials($child);
		}
		unset($child);
	}
};
$redactCredentials($response);
$data = json_encode($response);
if ($data === false) {
	http_response_code(502);
	exit;
}

header('Content-Type: application/json');
echo $data;

?>
