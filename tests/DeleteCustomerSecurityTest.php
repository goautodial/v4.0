<?php
// Run with: php tests/DeleteCustomerSecurityTest.php

declare(strict_types=1);

function runDeleteCustomerFixture(array $session, array $post, string $method = 'POST'): array
{
    $config = base64_encode(json_encode([$session, $post, $method]));
    $endpoint = realpath(__DIR__ . '/../php/DeleteCustomer.php');
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class LanguageHandler {
        public static function getInstance() { return new self(); }
        public function translateText($key) { echo $key; }
    }
    class DbHandler {
        public function getCustomerTypes() { return [['table_name' => 'clients_2']]; }
        public function deleteCustomer($id, $table) { $GLOBALS['deleted'] = [$id, $table]; return true; }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    define('CRM_CONTACTS_TABLE_NAME', 'vicidial_list');
    define('CRM_DEFAULT_SUCCESS_RESPONSE', '0');
    [$_SESSION, $_POST, $_SERVER['REQUEST_METHOD']] = json_decode(base64_decode(CONFIG), true);
    $GLOBALS['deleted'] = null;
    register_shutdown_function(function () {
        fwrite(STDERR, 'RESULT=' . json_encode(['status' => http_response_code(), 'deleted' => $GLOBALS['deleted']]));
    });
    $source = file_get_contents(ENDPOINT);
    $source = preg_replace('~require_once\(__DIR__\s*\.\s*\x27/[^\x27]+\x27\);~', '', $source);
    ob_start();
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'ENDPOINT'], [var_export($config, true), var_export($endpoint, true)], $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || !preg_match('/RESULT=(\{[^\n]*\})/', $errors, $match)) {
        throw new RuntimeException('Fixture failed: ' . $errors);
    }
    return [json_decode($match[1], true), $body];
}

$admin = ['username' => 'admin', 'userid' => 1, 'userrole' => 0, 'issue10091_csrf' => 'session-token'];
$valid = ['customerid' => '123', 'customer_type' => 'vicidial_list'];
$cases = [
    'anonymous' => [[], $valid, 401, null],
    'partial session' => [['username' => 'admin', 'userrole' => 0], $valid, 401, null],
    'non-admin' => [array_merge($admin, ['userrole' => 3]), $valid, 403, null],
    'missing role' => [['username' => 'admin', 'userid' => 1], $valid, 403, null],
    'unconfigured table' => [$admin, ['customerid' => '123', 'customer_type' => 'vicidial_users'], 403, null],
    'injected table' => [$admin, ['customerid' => '123', 'customer_type' => 'vicidial_list JOIN vicidial_users'], 400, null],
    'invalid id' => [$admin, ['customerid' => '1 OR 1=1', 'customer_type' => 'vicidial_list'], 400, null],
    'array id' => [$admin, ['customerid' => ['123'], 'customer_type' => 'vicidial_list'], 400, null],
    'contacts' => [$admin, $valid, 200, ['123', 'vicidial_list']],
    'configured type' => [$admin, ['customerid' => '5', 'customer_type' => 'clients_2'], 200, ['5', 'clients_2']],
];
foreach ($cases as $name => [$session, $post, $status, $deleted]) {
    $post['csrf_token'] = 'session-token';
    [$result, $body] = runDeleteCustomerFixture($session, $post);
    $actualStatus = $result['status'] ?: 200;
    if ($actualStatus !== $status || $result['deleted'] !== $deleted || ($deleted !== null && $body !== '0')) {
        throw new RuntimeException($name . ' failed: ' . json_encode([$result, $body]));
    }
    echo "PASS $name\n";
}
foreach ([null, '', 'wrong-token', ['session-token']] as $token) {
    $post = $valid;
    if ($token !== null) { $post['csrf_token'] = $token; }
    [$result] = runDeleteCustomerFixture($admin, $post);
    if ($result['status'] !== 403 || $result['deleted'] !== null) {
        throw new RuntimeException('Invalid CSRF token accepted: ' . json_encode($token));
    }
}
foreach ([array_merge($admin, ['issue10091_csrf' => 'other-session']), array_diff_key($admin, ['issue10091_csrf' => true])] as $session) {
    [$result] = runDeleteCustomerFixture($session, $valid + ['csrf_token' => 'session-token']);
    if ($result['status'] !== 403 || $result['deleted'] !== null) { throw new RuntimeException('Invalid session token accepted'); }
}
[$result] = runDeleteCustomerFixture($admin, $valid + ['csrf_token' => 'session-token'], 'GET');
if ($result['status'] !== 405 || $result['deleted'] !== null) { throw new RuntimeException('GET was not rejected'); }
echo "PASS CSRF validation and method enforcement\n";
