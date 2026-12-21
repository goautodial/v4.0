<?php
// Run with: php tests/CreateUserIssue10088RegressionTest.php

declare(strict_types=1);

function issue10088RunCreateUser(array $session, array $post, string $method = 'POST'): array
{
    $config = base64_encode(json_encode([$session, $post, $method]));
    $endpoint = realpath(__DIR__ . '/../php/CreateUser.php');
    $defaults = realpath(__DIR__ . '/../php/CRMDefaults.php');
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class LanguageHandler {
        public static function getInstance() { return new self(); }
        public function translationFor($key) { return $key; }
        public function translateText($key) { echo $key; }
    }
    class DbHandler {
        public function __construct() { $GLOBALS['db_constructed']++; }
        public function escape_string($value) { return $value; }
        public function createUser(...$args) { $GLOBALS['created'][] = $args; return USER_CREATED_SUCCESSFULLY; }
        public function auditUserCreation(...$args) { $GLOBALS['audits'][] = $args; return true; }
    }
    class ImageHandler {
        public function generateAvatarFileAndReturnURL(...$args) { $GLOBALS['avatars']++; return 'avatar.jpg'; }
    }
}
namespace {
    require DEFAULTS;
    [$_SESSION, $_POST, $_SERVER['REQUEST_METHOD']] = json_decode(base64_decode(CONFIG), true);
    $_FILES = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $GLOBALS['created'] = [];
    $GLOBALS['audits'] = [];
    $GLOBALS['db_constructed'] = 0;
    $GLOBALS['avatars'] = 0;
    register_shutdown_function(function () {
        fwrite(STDERR, "\nISSUE10088=" . json_encode(['status' => http_response_code() ?: 200, 'created' => $GLOBALS['created'], 'db' => $GLOBALS['db_constructed'], 'avatars' => $GLOBALS['avatars']]));
    });
    $source = file_get_contents(ENDPOINT);
    $source = preg_replace('~require_once\s*\(\s*__DIR__\s*\.\s*[\x27\x22]/[^\x27\x22]+[\x27\x22]\s*\)\s*;~', '', $source);
    $source = str_replace('__DIR__', var_export(dirname(ENDPOINT), true), $source);
    ob_start();
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'ENDPOINT', 'DEFAULTS'], [var_export($config, true), var_export($endpoint, true), var_export($defaults, true)], $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0 || !preg_match('/ISSUE10088=(\{[^\n]*\})/', $errors, $match)) {
        throw new RuntimeException('Fixture failed: ' . $errors);
    }
    return [json_decode($match[1], true), $body];
}

function issue10088ExpectDenied(array $result, string $name): void
{
    if ($result['status'] < 400 || $result['status'] >= 500 || $result['created'] !== [] || $result['avatars'] !== 0) {
        throw new RuntimeException($name . ': request was not safely rejected: ' . json_encode($result));
    }
}

$admin = ['username' => 'admin', 'userid' => 1, 'userrole' => 0, 'issue10088_csrf' => 'session-token'];
$valid = ['name' => 'new-user', 'password1' => 'password', 'password2' => 'password', 'email' => 'user@example.test', 'role' => '0', 'csrf_token' => 'session-token'];
$tests = [];
foreach ([
    'anonymous with forged admin fields' => [[], $valid + ['userrole' => 0, 'username' => 'admin', 'userid' => 1]],
    'partial session' => [['username' => 'admin', 'userrole' => 0, 'issue10088_csrf' => 'session-token'], $valid],
    'nonadmin with forged admin fields' => [array_merge($admin, ['userrole' => 3]), $valid + ['userrole' => 0]],
    'missing session role' => [array_diff_key($admin, ['userrole' => true]), $valid],
] as $name => [$session, $post]) {
    $tests[$name] = function () use ($session, $post, $name) {
        [$result] = issue10088RunCreateUser($session, $post);
        issue10088ExpectDenied($result, $name);
        if ($result['db'] !== 0) { throw new RuntimeException($name . ': database initialized before authorization'); }
    };
}
foreach ([null, '', 'wrong-token', ['session-token']] as $token) {
    $tests['CSRF token ' . json_encode($token)] = function () use ($admin, $valid, $token) {
        $post = $valid;
        if ($token === null) { unset($post['csrf_token']); } else { $post['csrf_token'] = $token; }
        [$result] = issue10088RunCreateUser($admin, $post);
        issue10088ExpectDenied($result, 'invalid CSRF token');
    };
}
foreach (['missing' => null, 'empty' => '', 'different' => 'other-token', 'array' => ['session-token']] as $name => $token) {
    $tests['CSRF session token ' . $name] = function () use ($admin, $valid, $token) {
        if ($token === null) { unset($admin['issue10088_csrf']); } else { $admin['issue10088_csrf'] = $token; }
        [$result] = issue10088RunCreateUser($admin, $valid);
        issue10088ExpectDenied($result, 'invalid CSRF session token');
    };
}
$tests['GET cannot create users'] = function () use ($admin, $valid) {
    [$result] = issue10088RunCreateUser($admin, $valid, 'GET');
    issue10088ExpectDenied($result, 'GET');
};
foreach (['-1', '5', '0 OR 1=1', '0admin', '', ['0']] as $role) {
    $tests['invalid role ' . json_encode($role)] = function () use ($admin, $valid, $role) {
        $valid['role'] = $role;
        [$result] = issue10088RunCreateUser($admin, $valid);
        issue10088ExpectDenied($result, 'invalid role ' . json_encode($role));
    };
}
foreach (['0', '1', '2', '3', '4'] as $role) {
    $tests['admin creates role ' . $role] = function () use ($admin, $valid, $role) {
        $valid['role'] = $role;
        [$result, $body] = issue10088RunCreateUser($admin, $valid);
        if ($result['status'] !== 200 || count($result['created']) !== 1 || (string) $result['created'][0][4] !== $role || $body !== 'success') {
            throw new RuntimeException('Valid role failed: ' . json_encode([$result, $body]));
        }
    };
}

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
