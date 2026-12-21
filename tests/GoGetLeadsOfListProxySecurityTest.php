<?php
// Run with: php tests/GoGetLeadsOfListProxySecurityTest.php
function proxyFixture($session, $list, $permission = 'R', $response = 'success') {
    $config = base64_encode(json_encode([$session, $list, $permission, $response]));
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function goGetPermissions($name) { return (object)['list_read' => $GLOBALS['permission']]; }
        public function API_Request($folder, $fields, $raw, $timeout) {
            $GLOBALS['call'] = [$folder, $fields, $raw, $timeout];
            return (object)['result' => $GLOBALS['response'], 'data' => [(object)['phone_number' => '555'], (object)['phone_number' => '777']]];
        }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    [$_SESSION, $list, $GLOBALS['permission'], $GLOBALS['response']] = json_decode(base64_decode(CONFIG), true);
    $_REQUEST = ['goListId' => $list, 'goUser' => 'spoof', 'log_group' => 'OTHER'];
    $GLOBALS['call'] = null;
    register_shutdown_function(function () { fwrite(STDERR, 'RESULT=' . json_encode([http_response_code() ?: 200, $GLOBALS['call']])); });
    $source = file_get_contents(ENDPOINT);
    $source = preg_replace('~require_once\(__DIR__\s*\.\s*[\x27\x22]/[^\x27\x22]+[\x27\x22]\);~', '', $source);
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'ENDPOINT'], [var_export($config, true), var_export(__DIR__ . '/../php/dashboard/API_goGetLeadsOfList.php', true)], $code);
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('Could not start fixture');
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($p) !== 0 || !preg_match('/RESULT=(\[[^\n]*\])/', $err, $m)) throw new RuntimeException('Fixture failed: ' . $err);
    return [json_decode($m[1], true), $body];
}
function proxyExpect($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$admin = ['username' => 'alice', 'userid' => 1, 'user' => 'alice', 'usergroup' => 'SALES', 'userrole' => 0];
foreach ([[[], '123', 'R', 401], [array_diff_key($admin, ['usergroup' => 1]), '123', 'R', 401], [array_merge($admin, ['userrole' => 3]), '123', 'R', 403], [$admin, ['123'], 'R', 400], [$admin, '1 OR 1=1', 'R', 400], [$admin, '123', 'N', 403]] as [$session, $list, $permission, $status]) {
    [$result, $body] = proxyFixture($session, $list, $permission);
    proxyExpect($result === [$status, null] && $body === '', 'Unauthorized proxy request accepted');
}
[$result, $body] = proxyFixture($admin, '123');
proxyExpect($result === [200, ['goUploadLeads', ['goAction' => 'goGetLeadsOfList', 'goListId' => '123'], false, 100]] && $body === '555,777,', 'Authorized proxy response changed');
[$result, $body] = proxyFixture($admin, '123', 'R', 'error');
proxyExpect($result[0] === 403 && $body === '', 'API error leaked data');
echo "GoGetLeadsOfList proxy security tests passed\n";
