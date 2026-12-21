<?php
// Run with: php tests/DashboardGuardTest.php
// Dashboard access regression tests. Security reporter: Muhammad Subhan.
declare(strict_types=1);

function runDashboardGuard(array $session, $permission): array
{
    $config = base64_encode(json_encode([$session, $permission]));
    $guard = __DIR__ . '/../php/dashboard/DashboardGuard.php';
    $code = <<<'PHP'
namespace creamy {
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function goGetPermissions($type) {
            $GLOBALS['permissionCalls'][] = $type;
            if ($GLOBALS['permission'] === 'throw') { throw new \RuntimeException(); }
            return is_array($GLOBALS['permission']) ? (object) $GLOBALS['permission'] : $GLOBALS['permission'];
        }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    define('CRM_DEFAULTS_USER_ROLE_TEAMLEADER', 2);
    [$_SESSION, $GLOBALS['permission']] = json_decode(base64_decode(CONFIG), true);
    $GLOBALS['permissionCalls'] = [];
    register_shutdown_function(function () { fwrite(STDERR, json_encode([http_response_code() ?: 200, $GLOBALS['permissionCalls']])); });
    $source = file_get_contents(GUARD);
    $source = str_replace("require_once __DIR__ . '/../APIHandler.php';", '', $source);
    eval('?>' . $source);
    requireDashboardAccess();
    echo 'allowed';
}
PHP;
    $code = str_replace(['CONFIG', 'GUARD'], [var_export($config, true), var_export($guard, true)], $code);
    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $result = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0) { throw new RuntimeException($result); }
    return [json_decode($result, true), $body];
}

$admin = ['username' => 'admin', 'userid' => 1, 'user' => 'admin', 'usergroup' => 'ADMIN', 'userrole' => 0];
$cases = [
    [[], ['dashboard_display' => 'Y'], 401, false],
    [array_diff_key($admin, ['usergroup' => true]), ['dashboard_display' => 'Y'], 401, false],
    [array_merge($admin, ['usergroup' => []]), ['dashboard_display' => 'Y'], 401, false],
    [array_merge($admin, ['userrole' => 3]), ['dashboard_display' => 'Y'], 403, false],
    [array_merge($admin, ['userrole' => '0']), ['dashboard_display' => 'Y'], 403, false],
    [$admin, null, 403, true],
    [$admin, [], 403, true],
    [$admin, ['dashboard_display' => 'N'], 403, true],
    [$admin, 'throw', 403, true],
    [$admin, ['dashboard_display' => 'Y'], 200, true],
    [array_merge($admin, ['userrole' => 2]), ['dashboard_display' => 'Y'], 200, true],
];
foreach ($cases as $i => [$session, $permission, $status, $called]) {
    [$result, $body] = runDashboardGuard($session, $permission);
    if ($result !== [$status, $called ? ['dashboard'] : []] || $body !== ($status === 200 ? 'allowed' : '')) {
        throw new RuntimeException("Case $i failed: " . json_encode([$result, $body]));
    }
}
$endpoint = file_get_contents(__DIR__ . '/../php/dashboard/API_getAgentInformation.php');
if (strpos($endpoint, "requireDashboardAccess();") === false || strpos($endpoint, 'requireDashboardAccess();') > strpos($endpoint, 'API_getUserInfo(')) {
    throw new RuntimeException('Agent information proxy is not guarded before the API call');
}
echo "Dashboard guard tests passed\n";
