<?php
// Run with: php tests/DncWebDeletionGuardTest.php
namespace creamy {
    class SessionHandler {}
    class APIHandler {
        public static $permission = 'D';
        public static $sent = [];
        public static function getInstance() { return new self(); }
        public function goGetPermissions($type) { return (object) ['list_delete' => self::$permission]; }
        public function API_actionDNC($fields) { self::$sent[] = $fields; return (object) ['result' => 'success']; }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 'admin');
    function runDncWeb($post, $sessionOverrides = [], $method = 'POST', $permission = 'D') {
        $_SESSION = array_merge(['username' => 'u', 'userid' => '1', 'user' => 'u', 'usergroup' => 'ADMIN', 'userrole' => 'admin', 'dnc_csrf' => 'token'], $sessionOverrides);
        $_POST = array_merge(['stageDNC' => 'DELETE', 'campaign_id' => 'C1', 'phone_numbers' => '123', 'csrf_token' => 'token'], $post);
        $_SERVER['REQUEST_METHOD'] = $method;
        \creamy\APIHandler::$permission = $permission;
        \creamy\APIHandler::$sent = [];
        http_response_code(200);
        $source = file_get_contents(__DIR__ . '/../php/ActionDNC.php');
        $source = preg_replace('~require_once\(__DIR__\s*\.\s*[\'"]/[^\'"]+[\'"]\);~', '', $source);
        $source = str_replace('exit;', 'throw new \\RuntimeException("rejected");', $source);
        ob_start();
        try { eval('?>' . $source); } catch (\RuntimeException $e) {}
        ob_end_clean();
        return [http_response_code(), \creamy\APIHandler::$sent];
    }
    function checkDncWeb($condition, $message) { if (!$condition) throw new \RuntimeException($message); }
    foreach ([
        [[], ['user' => ''], 'POST', 'D', 401],
        [[], ['userrole' => 'agent'], 'POST', 'D', 403],
        [[], [], 'GET', 'D', 405],
        [['csrf_token' => 'bad'], [], 'POST', 'D', 403],
        [[], [], 'POST', 'R', 403],
        [['campaign_id' => 'INTERNAL'], [], 'POST', 'D', 403],
        [['campaign_id' => '', 'confirm_global_delete' => '0'], [], 'POST', 'D', 403],
    ] as [$post, $session, $method, $permission, $expected]) {
        [$status, $sent] = runDncWeb($post, $session, $method, $permission);
        checkDncWeb($status === $expected && !$sent, 'Guard failed for ' . json_encode([$post, $session, $method, $permission]));
    }
    [$status, $sent] = runDncWeb(['campaign_id' => 'INTERNAL', 'confirm_global_delete' => '1']);
    checkDncWeb($status === 200 && ($sent[0]['confirm_global_delete'] ?? null) === '1', 'Global confirmation not forwarded');
    [$status, $sent] = runDncWeb(['confirm_global_delete' => '1']);
    checkDncWeb($status === 200 && !isset($sent[0]['confirm_global_delete']), 'Campaign deletion forwarding failed');
    [$status, $sent] = runDncWeb(['stageDNC' => 'ADD'], [], 'POST', 'N');
    checkDncWeb($status === 200 && count($sent) === 1, 'Add should not require delete permission');
    echo "DNC web deletion guards passed\n";
}
