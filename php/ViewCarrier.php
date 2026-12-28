<?php

declare(strict_types=1);

// Security issue #10043 reported by Muhammad Subhan: https://goautodial.org/issues/10043
require_once(__DIR__ . '/SessionHandler.php');
$session_class = new \creamy\SessionHandler();

if (empty($_SESSION['username']) || empty($_SESSION['userid']) || !is_string($_SESSION['user'] ?? null) || $_SESSION['user'] === '' || !is_string($_SESSION['usergroup'] ?? null) || $_SESSION['usergroup'] === '') {
    http_response_code(401);
    exit;
}

require_once(__DIR__ . '/APIHandler.php');
$api = \creamy\APIHandler::getInstance();
$perm = $api->goGetPermissions('carriers');
if (($_SESSION['userrole'] ?? null) !== CRM_DEFAULTS_USER_ROLE_ADMIN && ($perm->carriers_read ?? null) !== 'R') {
    http_response_code(403);
    exit;
}

$carrierId = $_POST['carrier_id'] ?? null;
if (!is_string($carrierId) || $carrierId === '') {
    http_response_code(400);
    exit;
}

// APIHandler forwards the authenticated session identity for downstream tenant scoping.
$result = $api->API_getCarrierInfo($carrierId);
header('Content-Type: application/json');
echo json_encode($result);
