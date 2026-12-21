<?php
/** Dashboard proxy access control. Security reporter: Muhammad Subhan. */

require_once __DIR__ . '/../APIHandler.php';

function requireDashboardAccess(): void
{
    foreach (['username', 'user', 'usergroup'] as $key) {
        if (!isset($_SESSION[$key]) || !is_string($_SESSION[$key]) || trim($_SESSION[$key]) === '') {
            http_response_code(401);
            exit;
        }
    }
    if (!isset($_SESSION['userid']) || (!is_string($_SESSION['userid']) && !is_int($_SESSION['userid'])) || trim((string) $_SESSION['userid']) === '') {
        http_response_code(401);
        exit;
    }
    if (!isset($_SESSION['userrole']) || !in_array($_SESSION['userrole'], [CRM_DEFAULTS_USER_ROLE_ADMIN, CRM_DEFAULTS_USER_ROLE_TEAMLEADER], true)) {
        http_response_code(403);
        exit;
    }
    try {
        $permission = \creamy\APIHandler::getInstance()->goGetPermissions('dashboard');
        if (!is_object($permission) || ($permission->dashboard_display ?? null) !== 'Y') {
            http_response_code(403);
            exit;
        }
    } catch (\Throwable $e) {
        http_response_code(403);
        exit;
    }
}
