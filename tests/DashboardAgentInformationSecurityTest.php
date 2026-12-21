<?php
// Run with: php tests/DashboardAgentInformationSecurityTest.php
// Security reporter: Muhammad Subhan.
declare(strict_types=1);

function runAgentProxy(array $session, $target, $upstream, $permission = 'Y'): array
{
    $config = base64_encode(json_encode([$session, $target, $upstream, $permission]));
    $guard = realpath(__DIR__ . '/../php/dashboard/DashboardGuard.php');
    $endpoint = realpath(__DIR__ . '/../php/dashboard/API_getAgentInformation.php');
    $code = <<<'PHP'
namespace creamy {
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function goGetPermissions($type) { return (object) ['dashboard_display' => $GLOBALS['permission']]; }
        public function API_getUserInfo($user) { $GLOBALS['calls'][] = $user; return $GLOBALS['upstream']; }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    define('CRM_DEFAULTS_USER_ROLE_TEAMLEADER', 2);
    [$_SESSION, $target, $GLOBALS['upstream'], $GLOBALS['permission']] = json_decode(base64_decode(CONFIG));
    $_SESSION = (array) $_SESSION;
    $_REQUEST = ['user' => $target, 'usergroup' => 'FORGED'];
    $GLOBALS['calls'] = [];
    register_shutdown_function(function () { fwrite(STDERR, 'META=' . json_encode([http_response_code() ?: 200, $GLOBALS['calls']])); });
    $guard = file_get_contents(GUARD);
    $guard = str_replace("require_once __DIR__ . '/../APIHandler.php';", '', $guard);
    eval('?>' . $guard);
    $source = file_get_contents(ENDPOINT);
    $source = str_replace("require_once(__DIR__ . '/DashboardGuard.php');", '', $source);
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'GUARD', 'ENDPOINT'], [var_export($config, true), var_export($guard, true), var_export($endpoint, true)], $code);
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) { throw new RuntimeException('Could not start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc) !== 0 || !preg_match('/META=(\[[^\n]*\])/', $errors, $match)) { throw new RuntimeException($errors); }
    return [json_decode($match[1], true), $body];
}

$session = ['username' => 'admin', 'userid' => 1, 'user' => 'admin', 'usergroup' => 'SALES', 'userrole' => 0];
$row = ['vla_user' => 'alice', 'vu_user_group' => 'SALES', 'vu_full_name' => 'Alice', 'vu_user_id' => 42, 'pass' => 'SECRET', 'vla_status' => ['nested' => 'SECRET']];
$online = ['result' => 'success', 'data' => ['0' => $row, 'incallstoday' => '3', 'secret' => 'SECRET'], 'dataGo' => ['password' => 'SECRET'], 'avatar' => ['data' => 'SECRET']];
$offline = ['result' => 'success', 'data' => ['user' => 'alice', 'user_id' => 42, 'user_group' => 'SALES', 'full_name' => 'Alice', 'pass' => 'SECRET'], 'avatar' => ['data' => 'SECRET']];
foreach ([$online, $offline] as $response) {
    [$meta, $body] = runAgentProxy($session, 'alice', $response);
    $json = json_decode($body, true);
    if ($meta !== [200, ['alice']] || ($json['result'] ?? null) !== 'success' || strpos($body, 'SECRET') !== false || isset($json['avatar'])) { throw new RuntimeException('Allowed response failed: ' . $body); }
    if (isset($response['data'][0])) {
        if (($json['data'][0]['vu_full_name'] ?? null) !== 'Alice' || ($json['data']['incallstoday'] ?? null) !== '3' || isset($json['data'][0]['vla_status'])) { throw new RuntimeException('Online response changed or leaked'); }
    } elseif (($json['data']['user'] ?? null) !== 'alice' || ($json['data']['user_group'] ?? null) !== 'SALES') { throw new RuntimeException('Offline response changed'); }
}
$bad = [
    ['result' => 'success', 'data' => array_merge($offline['data'], ['user_group' => 'OTHER'])],
    ['result' => 'success', 'data' => array_diff_key($offline['data'], ['user_group' => true])],
    ['result' => 'success', 'data' => array_merge($offline['data'], ['user' => 'bob'])],
    ['result' => 'success', 'data' => ['0' => $row, '1' => array_merge($row, ['vu_user_group' => 'OTHER'])]],
    ['result' => 'success', 'data' => ['incallstoday' => 0]],
    ['result' => 'error', 'message' => 'SECRET'],
];
foreach ($bad as $response) {
    [$meta, $body] = runAgentProxy($session, 'alice', $response);
    if ($meta !== [403, ['alice']] || $body !== '') { throw new RuntimeException('Unsafe response accepted: ' . $body); }
}
foreach ([[[], 'alice', 'Y', 401], [$session, 'alice', 'N', 403], [$session, ['alice'], 'Y', 400]] as [$s, $target, $permission, $status]) {
    [$meta, $body] = runAgentProxy($s, $target, $online, $permission);
    if ($meta !== [$status, []] || $body !== '') { throw new RuntimeException('Request was not rejected before lookup'); }
}
echo "Dashboard agent information security tests passed\n";
