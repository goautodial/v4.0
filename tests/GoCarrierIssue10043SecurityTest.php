<?php
// Run with: php tests/GoCarrierIssue10043SecurityTest.php
function expectCarrier($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function log_action(...$args) { $GLOBALS['carrierLogs'][] = $args; }
class CarrierDB {
    public $tables, $conditions = [], $lastError = '', $tenantFailure = false;
    function __construct($tables) { $this->tables = $tables; }
    function escape($value) { return $value; }
    function where($key, $value, $op = '=') { $this->conditions[] = [$key, $value, $op]; return $this; }
    function orderBy(...$args) { return $this; }
    function get($table, $limit = null, $columns = '*') {
        $conditions = $this->conditions; $this->conditions = [];
        if ($table === 'go_multi_tenant' && $this->tenantFailure) { $this->lastError = 'lookup failed'; return []; }
        $rows = array_values(array_filter($this->tables[$table] ?? [], function ($row) use ($conditions) {
            foreach ($conditions as [$key, $value, $op]) {
                if (strtoupper($op) === 'IN' ? !in_array($row[$key] ?? null, $value, true) : ($row[$key] ?? null) !== $value) return false;
            }
            return true;
        }));
        return $limit ? array_slice($rows, 0, (int) $limit) : $rows;
    }
    function getOne($table, $columns = '*') { return $this->get($table, 1, $columns)[0] ?? null; }
    function getLastError() { return $this->lastError; }
    function getLastQuery() { return 'SELECT carrier'; }
}
function runCarrier($action, $opts = []) {
    $group = $opts['group'] ?? 'A';
    $user = array_merge(['user' => 'manager', 'user_level' => 9, 'active' => 'Y', 'user_group' => $group], $opts['user'] ?? []);
    $base = ['carrier_name' => 'Carrier', 'server_ip' => '127.0.0.1', 'protocol' => 'SIP', 'active' => 'Y', 'registration_string' => 'SECRET', 'account_entry' => 'SECRET', 'dialplan_entry' => 'SECRET', 'globals_string' => 'SECRET'];
    $astDB = new CarrierDB(['vicidial_users' => [$user], 'vicidial_server_carriers' => [
        $base + ['carrier_id' => 'own', 'user_group' => 'A'],
        $base + ['carrier_id' => 'foreign', 'user_group' => 'B'],
        $base + ['carrier_id' => 'shared', 'user_group' => '---ALL---'],
    ]]);
    $goDB = new CarrierDB(['go_multi_tenant' => $opts['tenants'] ?? [], 'user_access_group' => [['user_group' => $group, 'permissions' => json_encode(['carriers' => $opts['permissions'] ?? ['carriers_read' => 'R', 'carriers_update' => 'U']])]]]);
    $goDB->tenantFailure = $opts['tenantFailure'] ?? false;
    $goUser = 'manager'; $check_result = $opts['auth'] ?? 1; $log_ip = '';
    $_REQUEST = ['carrier_id' => $opts['id'] ?? 'own', 'log_user' => 'other', 'log_group' => 'ADMIN'];
    $path = __DIR__ . '/../goAPIv2/goCarriers/' . $action . '.php';
    $source = file_get_contents($path);
    $source = str_replace("include_once __DIR__ . '/goAPI.php';", '', $source);
    $source = str_replace('__DIR__', var_export(dirname(realpath($path)), true), $source);
    $apiresults = null; $GLOBALS['carrierLogs'] = [];
    eval('?>' . $source);
    return $apiresults;
}
foreach (['goGetAllCarriers', 'goGetCarrierInfo'] as $action) {
    foreach ([['auth' => 0], ['user' => ['active' => 'N']], ['user' => ['user_level' => 8]], ['permissions' => []]] as $opts) {
        expectCarrier(runCarrier($action, $opts)['result'] !== 'success', "$action allowed unauthorized user");
    }
}
$list = runCarrier('goGetAllCarriers');
expectCarrier($list['carrier_id'] === ['own', 'shared'], 'list scope incorrect');
expectCarrier(strpos(json_encode($list), 'SECRET') === false, 'list leaked configuration');
expectCarrier(runCarrier('goGetCarrierInfo', ['id' => 'foreign'])['result'] !== 'success', 'foreign detail disclosed');
expectCarrier(runCarrier('goGetCarrierInfo', ['id' => 'missing'])['result'] !== 'success', 'group predicate bypassed carrier ID');
expectCarrier(runCarrier('goGetCarrierInfo')['data']['account_entry'] === 'SECRET', 'owner update access denied');
foreach ([['id' => 'shared'], ['permissions' => ['carriers_read' => 'R']]] as $opts) {
    expectCarrier(strpos(json_encode(runCarrier('goGetCarrierInfo', $opts)), 'SECRET') === false, 'detail leaked configuration');
}
$admin = runCarrier('goGetCarrierInfo', ['group' => 'ADMIN', 'permissions' => [], 'id' => 'foreign']);
expectCarrier(($admin['data']['account_entry'] ?? '') === 'SECRET', 'verified global admin denied');
foreach ([['tenants' => [['tenant_id' => 'ADMIN']]], ['tenantFailure' => true]] as $opts) {
    expectCarrier(runCarrier('goGetCarrierInfo', $opts + ['group' => 'ADMIN', 'permissions' => [], 'id' => 'foreign'])['result'] !== 'success', 'unverified admin got global access');
}
echo "Carrier issue #10043 security tests passed.\n";
