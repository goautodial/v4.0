<?php
// Run with: php tests/EmergencyLogoutProxySecurityTest.php
// Security issue reported by Muhammad Subhan.
declare(strict_types=1);
function emergencyProxyTest(array $config): array {
    $endpoint = realpath(__DIR__ . '/../php/EmergencyLogout.php');
    $code = <<<'PHP'
namespace creamy {
class APIHandler {
    public static function getInstance() { return new self(); }
    public function goGetPermissions($type) { return (object) ['user_update' => $GLOBALS['fixture']['permission'] ?? null]; }
    public function API_Request($folder, $fields) { $GLOBALS['calls']++; return (object) ['result' => 'success']; }
}
}
namespace {
$GLOBALS['fixture'] = json_decode(base64_decode(CONFIG), true);
$GLOBALS['calls'] = 0;
$_SESSION = $GLOBALS['fixture']['session'];
$_POST = $GLOBALS['fixture']['post'];
$_SERVER['REQUEST_METHOD'] = $GLOBALS['fixture']['method'];
register_shutdown_function(function () { fwrite(STDERR, 'META=' . json_encode(['status' => http_response_code(), 'calls' => $GLOBALS['calls']])); });
require_once DEFAULTS;
$source = file_get_contents(ENDPOINT);
$source = preg_replace('~require_once\(__DIR__ \. \x27/SessionHandler\.php\x27\);\s*\$session_class = new \\\\creamy\\\\SessionHandler\(\);~', '', $source, 1, $count);
if ($count !== 1) { throw new \RuntimeException('Cannot isolate session'); }
$source = str_replace("require_once(__DIR__ . '/APIHandler.php');", '', $source);
$source = str_replace('__DIR__', var_export(dirname(ENDPOINT), true), $source);
eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'ENDPOINT', 'DEFAULTS'], [var_export(base64_encode(json_encode($config)), true), var_export($endpoint, true), var_export(realpath(__DIR__ . '/../php/CRMDefaults.php'), true)], $code);
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { throw new RuntimeException('Cannot start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($p);
    if ($exit !== 0 || !preg_match('/META=(\{.*\})/', $err, $m)) { throw new RuntimeException('Fixture failed: ' . $err); }
    return json_decode($m[1], true);
}
$base = ['session' => ['username' => 'admin', 'userid' => 1, 'user' => 'admin', 'usergroup' => 'SALES', 'userrole' => 0, 'emergency_logout_csrf' => 'secret'], 'post' => ['goUserAgent' => 'agent', 'csrf_token' => 'secret'], 'method' => 'POST', 'permission' => 'U'];
$cases = [];
$c = $base; $c['session'] = []; $cases['anonymous'] = [$c, 401, 0];
$c = $base; $c['session']['userrole'] = 3; $cases['non-admin'] = [$c, 403, 0];
$c = $base; $c['method'] = 'GET'; $cases['GET'] = [$c, 405, 0];
$c = $base; unset($c['post']['csrf_token']); $cases['missing CSRF'] = [$c, 403, 0];
$c = $base; $c['post']['csrf_token'] = 'forged'; $cases['bad CSRF'] = [$c, 403, 0];
$c = $base; $c['permission'] = 'N'; $cases['missing permission'] = [$c, 403, 0];
$c = $base; $c['post']['goUserAgent'] = []; $cases['invalid target'] = [$c, 400, 0];
$cases['authorized'] = [$base, false, 1];
foreach ($cases as $name => [$config, $status, $calls]) {
    $result = emergencyProxyTest($config);
    if ($result['status'] !== $status || $result['calls'] !== $calls) { throw new RuntimeException($name . ': ' . json_encode($result)); }
    echo "PASS $name\n";
}
