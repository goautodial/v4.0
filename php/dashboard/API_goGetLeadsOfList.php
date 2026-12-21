<?php
// Security report by Muhammad Subhan.
require_once(__DIR__ . '/../SessionHandler.php');
$session_class = new \creamy\SessionHandler();
if (empty($_SESSION['username']) || empty($_SESSION['userid']) ||
    !is_string($_SESSION['user'] ?? null) || $_SESSION['user'] === '' ||
    !is_string($_SESSION['usergroup'] ?? null) || $_SESSION['usergroup'] === '') {
    http_response_code(401);
    exit;
}
if (($_SESSION['userrole'] ?? null) !== CRM_DEFAULTS_USER_ROLE_ADMIN) {
    http_response_code(403);
    exit;
}
$listId = $_REQUEST['goListId'] ?? null;
if ((!is_string($listId) && !is_int($listId)) || !preg_match('/^[0-9]+$/D', (string) $listId)) {
    http_response_code(400);
    exit;
}
require_once(__DIR__ . '/../APIHandler.php');
$api = \creamy\APIHandler::getInstance();
$permissions = $api->goGetPermissions('list');
if (($permissions->list_read ?? 'N') !== 'R') {
    http_response_code(403);
    exit;
}
$output = $api->API_Request('goUploadLeads', [
    'goAction' => 'goGetLeadsOfList',
    'goListId' => (string) $listId,
], false, 100);
if (($output->result ?? '') !== 'success' || !is_array($output->data ?? null)) {
    http_response_code(403);
    exit;
}
foreach ($output->data as $value) {
    echo ($value->phone_number ?? '') . ',';
}
