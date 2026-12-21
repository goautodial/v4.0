<?php
declare(strict_types=1);

/**
 * @file        EmergencyLogout.php
 * @brief       Handles Emergency Logout Request
 * @copyright   Copyright (c) 2018 GOautodial Inc.
 * @author      Demian Lizandro A, Biscocho
 * @author      Alexander Jim H. Abenoja
 * @author      Jerico James F. Milo
 *
 * @par <b>License</b>:
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <http://www.gnu.org/licenses/>.
*/

// Security issue reported by Muhammad Subhan.
require_once(__DIR__ . '/CRMDefaults.php');
require_once(__DIR__ . '/SessionHandler.php');
$session_class = new \creamy\SessionHandler();
if (empty($_SESSION['username']) || empty($_SESSION['userid']) || !is_string($_SESSION['user'] ?? null) || $_SESSION['user'] === '' || !is_string($_SESSION['usergroup'] ?? null) || $_SESSION['usergroup'] === '') {
    http_response_code(401);
    exit;
}
if (($_SESSION['userrole'] ?? null) !== CRM_DEFAULTS_USER_ROLE_ADMIN) {
    http_response_code(403);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!is_string($_SESSION['emergency_logout_csrf'] ?? null) || $_SESSION['emergency_logout_csrf'] === '' ||
    !is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['emergency_logout_csrf'], $_POST['csrf_token'])) {
    http_response_code(403);
    exit;
}
if (!is_string($_POST['goUserAgent'] ?? null) || trim($_POST['goUserAgent']) === '') {
    http_response_code(400);
    exit;
}
require_once(__DIR__ . '/APIHandler.php');

$api = \creamy\APIHandler::getInstance();
$permission = $api->goGetPermissions('user');
if (($permission->user_update ?? null) !== 'U') {
    http_response_code(403);
    exit;
}

/*
require_once('goCRMAPISettings.php');

	$url = gourl."/goDashboard/goAPI.php"; #URL to GoAutoDial API. (required)
	$postfields["goUser"] = goUser; #Username goes here. (required)
	$postfields["goPass"] = goPass;
	$postfields["goAction"] = "goEmergencyLogout"; #action performed by the [[API:Functions]]
	$postfields["responsetype"] = responsetype;
	$postfields["goUserAgent"] = ($_POST['goUserAgent'] ?? '');
	$postfields["log_user"] = ($_POST['log_user'] ?? '');
	$postfields["log_group"] = ($_POST['log_group'] ?? '');
	$postfields["log_ip"] = $_SERVER['REMOTE_ADDR'];
*/
	$postfields = [
        'goAction' => 'goEmergencyLogout',
        'goUserAgent' => ($_POST['goUserAgent'] ?? '')
    ];

    $output = $api->API_Request("goDashboard", $postfields);

    if (($output->result ?? null) === "success") {
        print CRM_DEFAULT_SUCCESS_RESPONSE;
    } else {
        http_response_code(403);
        echo 'Emergency logout failed';
    }

?>
