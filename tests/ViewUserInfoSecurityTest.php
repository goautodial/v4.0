<?php
// Run with: php tests/ViewUserInfoSecurityTest.php

declare(strict_types=1);

function securityExpect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

class UserInfoTestDB
{
    public $count = 0;
    private $kind;
    private $online;
    private $userQueries = 0;

    public function __construct($kind, $online) { $this->kind = $kind; $this->online = $online; }
    public function escape($value) { return $value; }
    public function where(...$args) { return $this; }
    public function orderBy(...$args) { return $this; }
    public function getRowCount() { return $this->count; }
    public function getValue(...$args) { return 0; }
    public function get(...$args) { $this->count = 0; return []; }
    public function getOne($table, $columns = null)
    {
        $this->count = 1;
        if ($table === 'vicidial_users') {
            $this->userQueries++;
            if ($this->userQueries === 1) { return ['user' => 'goAPI', 'user_level' => 9]; }
            if ($this->userQueries === 2) { return ['user_id' => 42, 'user' => 'alice']; }
            return ['user_id' => 42, 'user' => 'alice', 'full_name' => 'Alice Example',
                'pass' => 'vicidial-plain-secret', 'pass_hash' => 'vicidial-hash-secret',
                'phone_pass' => 'vicidial-phone-secret'];
        }
        if ($table === 'users' || $table === 'users us, locations lo') {
            return ['name' => 'alice', 'email' => 'alice@example.test',
                'password' => 'crm-password-secret', 'phone_pass' => 'crm-phone-secret'];
        }
        if ($table === 'go_avatars') { return ['data' => 'avatar']; }
        if ($table === 'vicidial_live_agents') {
            $this->count = $this->online ? 1 : 0;
            return $this->online ? ['user' => 'alice', 'status' => 'READY'] : null;
        }
        throw new RuntimeException('Unexpected query: ' . $table);
    }
}

function checkIfTenant($group, $db) { return false; }
function go_check_user_location($unused, $userId) { return 0; }
function error_handle(...$args) { return implode(' ', $args); }
if (!defined('DEFAULT_USERS')) { define('DEFAULT_USERS', ['VDAD', 'VDCL', 'goAPI']); }

function getUserInfoResult($online, $filter)
{
    $astDB = new UserInfoTestDB('asterisk', $online);
    $goDB = new UserInfoTestDB('crm', $online);
    $goUser = 'goAPI';
    $goPass = 'api-hash';
    $log_user = 'admin';
    $log_group = 'ADMIN';
    $_REQUEST = ['user' => 'alice', 'filter' => $filter];
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goUsers/goGetUserInfo.php');
    // The API dispatcher has already initialized these dependencies in production.
    $source = preg_replace('~include_once\s*\(__DIR__\s*\.\s*"/goAPI\.php"\s*\);~', '', $source, 1, $replaced);
    securityExpect($replaced === 1, 'Could not isolate the API dispatcher bootstrap');
    eval('?>' . $source);
    return $apiresults;
}

function runProxyFixture($session, $target, $upstream)
{
    $config = base64_encode(json_encode(['session' => $session, 'target' => $target, 'upstream' => $upstream]));
    $endpoint = realpath(__DIR__ . '/../php/ViewUserInfo.php');
    $code = <<<'PHP'
namespace ProxyFixture;
$config = json_decode(base64_decode(CONFIG), true);
$GLOBALS['proxy_fixture'] = $config;
$GLOBALS['proxy_calls'] = 0;
$GLOBALS['proxy_post'] = null;
foreach (['CURLOPT_URL', 'CURLOPT_POST', 'CURLOPT_TIMEOUT', 'CURLOPT_RETURNTRANSFER', 'CURLOPT_POSTFIELDS', 'CURLOPT_SSL_VERIFYPEER'] as $index => $name) {
    if (!defined($name)) { define($name, 10000 + $index); }
}
function curl_init() { return new \stdClass(); }
function curl_setopt($ch, $option, $value) { if ($option === CURLOPT_POSTFIELDS) { $GLOBALS['proxy_post'] = $value; } return true; }
function curl_exec($ch) { $GLOBALS['proxy_calls']++; return json_encode($GLOBALS['proxy_fixture']['upstream']); }
function curl_close($ch) {}
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_POST = ['user' => $config['target'], 'log_user' => 'forged', 'log_group' => 'FORGED'];
register_shutdown_function(function () {
    fwrite(STDERR, "\nFIXTURE=" . json_encode(['status' => http_response_code(), 'calls' => $GLOBALS['proxy_calls'], 'post' => $GLOBALS['proxy_post']]));
});
require_once dirname(ENDPOINT) . '/CRMDefaults.php';
$source = file_get_contents(ENDPOINT);
$source = str_replace('declare(strict_types=1);', 'declare(strict_types=1); namespace ProxyFixture;', $source);
$source = preg_replace('~require_once\s*\(__DIR__\s*\.\s*[\x27\x22]/SessionHandler\.php[\x27\x22]\s*\);\s*\$session_class\s*=\s*new\s+\\\\creamy\\\\SessionHandler\s*\(\s*\);~', '$_SESSION = $GLOBALS["proxy_fixture"]["session"];', $source, 1, $count);
if ($count !== 1) { throw new \RuntimeException('Could not isolate session bootstrap'); }
$source = str_replace('__DIR__', var_export(dirname(ENDPOINT), true), $source);
eval('?>' . $source);
PHP;
    $code = str_replace(['CONFIG', 'ENDPOINT'], [var_export($config, true), var_export($endpoint, true)], $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    securityExpect(is_resource($process), 'Could not start proxy fixture');
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    securityExpect($exit === 0, 'Proxy fixture crashed: ' . $errors);
    securityExpect((bool) preg_match('/FIXTURE=(\{[^\n]*\})/', $errors, $match), 'Missing proxy fixture result: ' . $errors);
    return [json_decode($match[1], true), $body];
}

$tests = [];
$tests['unauthenticated request is rejected even with forged identity'] = function () {
    $endpoint = realpath(__DIR__ . '/../php/ViewUserInfo.php');
    $code = '$_SERVER["REMOTE_ADDR"]="127.0.0.1"; $_POST=["user"=>"alice","log_user"=>"admin","log_group"=>"ADMIN"]; register_shutdown_function(function(){fwrite(STDERR,"\nSTATUS=".http_response_code());}); include ' . var_export($endpoint, true) . ';';
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    securityExpect(is_resource($process), 'Could not start endpoint subprocess');
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    securityExpect($exit === 0, 'Unauthenticated endpoint crashed: ' . $errors);
    securityExpect((bool) preg_match('/STATUS=(401|403)\b/', $errors), 'Expected HTTP 401 or 403, got: ' . $errors);
    securityExpect(strpos($body, 'secret') === false, 'Unauthenticated response exposed secret data');
};
$session = ['username' => 'alice', 'userid' => 42, 'user' => 'alice', 'usergroup' => 'SALES', 'userrole' => 3];
$olderResponse = ['result' => 'success', 'data' => ['user' => 'bob', 'pass' => 'old-pass-secret', 'pass_hash' => 'old-hash-secret', 'phone_pass' => 'old-phone-secret', 'nested' => [['password' => 'old-password-secret', 'name' => 'safe-name']]]];
$tests['authenticated non-owner cannot impersonate admin group'] = function () use ($session, $olderResponse) {
    $session['usergroup'] = 'ADMIN';
    list($meta, $body) = runProxyFixture($session, 'bob', $olderResponse);
    securityExpect($meta['status'] === 403, 'Non-admin non-owner must receive HTTP 403');
    securityExpect($meta['calls'] === 0, 'Denied request must not contact upstream');
    securityExpect(strpos($body, 'old-pass-secret') === false, 'Denied response leaked upstream data');
};
foreach (['owner' => [$session, 'alice'], 'admin' => [array_merge($session, ['userrole' => 0]), 'bob']] as $name => $case) {
    $tests[$name . ' can view user with recursive proxy redaction'] = function () use ($case, $olderResponse) {
        list($meta, $body) = runProxyFixture($case[0], $case[1], $olderResponse);
        securityExpect($meta['status'] === false || $meta['status'] === 200, 'Authorized request should succeed');
        securityExpect($meta['calls'] === 1, 'Authorized request must contact upstream once');
        securityExpect(($meta['post']['user'] ?? null) === $case[1], 'Requested user must reach upstream');
        securityExpect(($meta['post']['log_user'] ?? null) === 'alice' && ($meta['post']['session_user'] ?? null) === 'alice' && ($meta['post']['log_group'] ?? null) === 'SALES', 'Upstream identity must come from session');
        $response = json_decode($body, true);
        securityExpect(($response['result'] ?? null) === 'success' && ($response['data']['user'] ?? null) === 'bob', 'Proxy should preserve successful user data');
        securityExpect(($response['data']['nested'][0]['name'] ?? null) === 'safe-name', 'Proxy should preserve nested non-secret data');
        foreach (['old-pass-secret', 'old-hash-secret', 'old-phone-secret', 'old-password-secret'] as $secret) {
            securityExpect(strpos($body, $secret) === false, 'Proxy leaked upstream secret: ' . $secret);
        }
    };
}
foreach ([['offline', false, 'default'], ['online', true, 'default'], ['offline userInfo', false, 'userInfo'], ['online userInfo', true, 'userInfo']] as $case) {
    $tests[$case[0] . ' response redacts secrets'] = function () use ($case) {
        $result = getUserInfoResult($case[1], $case[2]);
        securityExpect(($result['result'] ?? null) === 'success', 'Expected a successful user lookup');
        $encoded = json_encode($result);
        securityExpect($encoded !== false, 'Response must be JSON encodable');
        foreach (['vicidial-plain-secret', 'vicidial-hash-secret', 'vicidial-phone-secret', 'crm-password-secret', 'crm-phone-secret'] as $secret) {
            securityExpect(strpos($encoded, $secret) === false, 'Secret leaked: ' . $secret);
        }
        securityExpect(strpos($encoded, 'alice') !== false, 'Non-secret user identity should remain available');
    };
}

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
