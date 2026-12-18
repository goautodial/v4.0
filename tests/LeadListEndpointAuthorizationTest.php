<?php
// Run with: php tests/LeadListEndpointAuthorizationTest.php

declare(strict_types=1);

function runEndpoint(string $endpoint, array $session, string $method, $token = 'session-token'): array
{
    $config = base64_encode(json_encode([$session, $method, $token]));
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class APIHandler {
        public static function getInstance() { $GLOBALS['initialized'] = true; return new self(); }
        public function API_Request($action, $fields) { $GLOBALS['request'] = [$action, $fields]; return (object)['result' => 'success']; }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    [$_SESSION, $_SERVER['REQUEST_METHOD'], $token] = json_decode(base64_decode(CONFIG), true);
    $_POST = ['listid' => '123'];
    if ($token !== null) { $_POST['csrf_token'] = $token; }
    $_FILES = [];
    $GLOBALS['initialized'] = false;
    $GLOBALS['request'] = null;
    register_shutdown_function(function () {
        fwrite(STDERR, 'RESULT=' . json_encode([http_response_code() ?: 200, $GLOBALS['initialized'], $GLOBALS['request']]));
    });
    $source = file_get_contents(ENDPOINT);
    $source = preg_replace('~require_once\(__DIR__\s*\.\s*[\x27\x22]/[^\x27\x22]+[\x27\x22]\);~', '', $source);
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'ENDPOINT'], [var_export($config, true), var_export($endpoint, true)], $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || !preg_match('/RESULT=(\[[^\n]*\])/', $errors, $match)) {
        throw new RuntimeException('Fixture failed: ' . $errors);
    }
    return [json_decode($match[1], true), $body];
}

$admin = ['username' => 'admin', 'userid' => 1, 'user' => 'admin', 'usergroup' => 'ADMIN', 'userrole' => 0, 'issue10091_csrf' => 'session-token'];
$cases = [
    'anonymous' => [[], 'POST', 401],
    'partial session' => [['username' => 'admin', 'userid' => 1, 'userrole' => 0], 'POST', 401],
    'invalid usergroup' => [array_merge($admin, ['usergroup' => []]), 'POST', 401],
    'missing role' => [array_diff_key($admin, ['userrole' => true]), 'POST', 403],
    'non-admin' => [array_merge($admin, ['userrole' => 3]), 'POST', 403],
    'string admin role' => [array_merge($admin, ['userrole' => '0']), 'POST', 403],
    'GET' => [$admin, 'GET', 405],
    'POST' => [$admin, 'POST', 200],
];
foreach (['AddLoadLeads.php', 'DeleteList.php'] as $file) {
    foreach ($cases as $name => [$session, $method, $expected]) {
        [$result, $body] = runEndpoint(__DIR__ . '/../php/' . $file, $session, $method);
        if ($result[0] !== $expected || $result[1] !== ($expected === 200)) {
            throw new RuntimeException("$file $name failed: " . json_encode([$result, $body]));
        }
        if ($expected === 200 && $file === 'DeleteList.php' && ($body !== '1' || $result[2] !== ['goLists', ['goAction' => 'goDeleteList', 'list_id' => '123', 'action' => 'delete_selected']])) {
            throw new RuntimeException("$file $name changed the successful request");
        }
        if ($expected === 200 && $file === 'AddLoadLeads.php' && (json_decode($body, true)['msg'] ?? '') !== 'No upload file was provided.') {
            throw new RuntimeException("$file $name did not reach upload validation");
        }
        echo "PASS $file $name\n";
    }
    foreach ([null, '', 'wrong-token', ['session-token']] as $token) {
        [$result] = runEndpoint(__DIR__ . '/../php/' . $file, $admin, 'POST', $token);
        if ($result[0] !== 403 || $result[1] || $result[2] !== null) {
            throw new RuntimeException("$file accepted invalid CSRF token: " . json_encode($token));
        }
    }
    foreach ([array_merge($admin, ['issue10091_csrf' => 'other-session']), array_diff_key($admin, ['issue10091_csrf' => true])] as $session) {
        [$result] = runEndpoint(__DIR__ . '/../php/' . $file, $session, 'POST');
        if ($result[0] !== 403 || $result[1]) { throw new RuntimeException("$file accepted an invalid session token"); }
    }
    echo "PASS $file CSRF validation\n";
}
