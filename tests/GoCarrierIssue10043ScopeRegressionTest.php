<?php
// Run with: php tests/GoCarrierIssue10043ScopeRegressionTest.php
// Handler-level regression tests; dispatcher authentication is represented by fixtures.
function carrier10043Assert($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function go_get_groupid($user, $db) { return $user === 'other' ? 'TENANT_B' : 'TENANT_A'; }
function checkIfTenant($group, $db) { return $group !== 'ADMIN'; }
function error_handle(...$args) { return 'error'; }
function log_action(...$args) { return 1; }

class Carrier10043DB {
    public $tables, $conditions = [], $count = 0;
    public function __construct($tables) { $this->tables = $tables; }
    public function escape($value) { return $value; }
    public function where($key, $value, $op = '=') { $this->conditions[] = ['AND', $key, $value, strtoupper($op)]; return $this; }
    public function orWhere($key, $value, $op = '=') { $this->conditions[] = ['OR', $key, $value, strtoupper($op)]; return $this; }
    public function orderBy(...$args) { return $this; }
    public function getLastQuery() { return 'fixture query'; }
    public function getLastError() { return ''; }
    public function getRowCount() { return $this->count; }
    private function matches($row, $conditions) {
        // SQL AND binds more tightly than OR, unless the expression is parenthesized.
        $disjunction = false; $conjunction = true;
        foreach ($conditions as [$join, $key, $value, $op]) {
            if (preg_match('/^\s*\(\s*(?:\w+\.)?user_group\s*=\s*\?\s+OR\s+(?:\w+\.)?user_group\s*=\s*\?\s*\)\s*$/i', $key)) {
                $match = in_array($row['user_group'] ?? null, $value, true);
            } else {
                $key = substr(strrchr('.' . $key, '.'), 1);
                $actual = $row[$key] ?? null;
                $match = $op === 'IN' ? in_array($actual, (array) $value, true) : ($actual !== null && (string) $actual === (string) $value);
            }
            if ($join === 'OR') { $disjunction = $disjunction || $conjunction; $conjunction = $match; }
            else { $conjunction = $conjunction && $match; }
        }
        return $disjunction || $conjunction;
    }
    public function get($table, $limit = null, $columns = '*') {
        $conditions = $this->conditions; $this->conditions = [];
        $table = explode(' ', $table)[0];
        if (!array_key_exists($table, $this->tables)) { throw new RuntimeException('Unexpected table ' . $table); }
        $rows = array_values(array_filter($this->tables[$table], function ($row) use ($conditions) { return $this->matches($row, $conditions); }));
        if (is_numeric($limit) && (int) $limit > 0) { $rows = array_slice($rows, 0, (int) $limit); }
        $this->count = count($rows);
        return $rows;
    }
    public function getOne($table, $columns = '*') { $rows = $this->get($table, 1, $columns); return $rows[0] ?? null; }
    public function getValue($table, $column, $limit = null) { $row = $this->getOne($table, $column); return $row[$column] ?? null; }
}

function carrier10043Run($action, $options = []) {
    $base = ['carrier_name' => 'Carrier', 'server_ip' => '192.0.2.1', 'protocol' => 'SIP', 'active' => 'Y', 'registration_string' => 'register => user:REG_SECRET_10043@example.org', 'account_entry' => 'secret=ACCOUNT_SECRET_10043', 'globals_string' => 'GLOBAL_SECRET_10043', 'dialplan_entry' => 'DIAL_SECRET_10043'];
    $astDB = new Carrier10043DB(['vicidial_users' => [
        ['user' => 'manager', 'user_id' => 1, 'pass_hash' => 'api-hash', 'user_level' => 9, 'user_group' => 'TENANT_A', 'active' => 'Y'],
        ['user' => 'other', 'user_id' => 2, 'pass_hash' => 'other-hash', 'user_level' => 9, 'user_group' => 'TENANT_B', 'active' => 'Y'],
    ], 'vicidial_user_groups' => [['user_group' => 'TENANT_A'], ['user_group' => 'TENANT_B']], 'vicidial_server_carriers' => $options['carriers'] ?? [
        array_merge($base, ['carrier_id' => 'OWN_DECOY', 'user_group' => 'TENANT_A']),
        array_merge($base, ['carrier_id' => 'OWN_TARGET', 'user_group' => 'TENANT_A']),
        array_merge($base, ['carrier_id' => 'SHARED', 'user_group' => '---ALL---']),
        array_merge($base, ['carrier_id' => 'FOREIGN', 'user_group' => 'TENANT_B']),
    ]]);
    $permissions = $options['permissions'] ?? ['carriers' => ['carriers_read' => 'R', 'carriers_update' => 'U']];
    $goDB = new Carrier10043DB(['users' => [['name' => 'manager', 'userid' => 1, 'user_group' => 'TENANT_A']], 'user_access_group' => [['user_group' => 'TENANT_A', 'permissions' => json_encode($permissions)]], 'go_multi_tenant' => []]);
    $goUser = 'manager'; $goPass = 'api-hash'; $session_user = $options['session'] ?? 'manager';
    $check_result = $options['auth'] ?? 1; $auth = $check_result; $allowedAPIAccess = 1;
    $log_user = $session_user; $log_group = go_get_groupid($session_user, $astDB); $log_ip = '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $options['input'] ?? []; $_GET = []; $_REQUEST = $_POST;
    $path = __DIR__ . '/../goAPIv2/goCarriers/' . $action . '.php';
    $source = file_get_contents($path);
    $source = preg_replace('~include_once\s*(?:\(\s*__DIR__\s*\.\s*["\']/goAPI\.php["\']\s*\)|__DIR__\s*\.\s*["\']/goAPI\.php["\'])\s*;~', '', $source, 1, $replaced);
    carrier10043Assert($replaced === 1, 'Could not isolate dispatcher');
    $source = str_replace('__DIR__', var_export(dirname(realpath($path)), true), $source);
    $apiresults = null; $APIResult = null;
    ob_start();
    try { eval('?>' . $source); } finally { $output = ob_get_clean(); }
    return [$apiresults ?? $APIResult, $output];
}

$cases = [];
$cases['list uses trusted identity, scopes groups and excludes secrets'] = function () {
    [$result, $output] = carrier10043Run('goGetAllCarriers', ['input' => ['session_user' => 'other', 'log_user' => 'other', 'log_group' => 'TENANT_B']]);
    carrier10043Assert(($result['result'] ?? null) === 'success', 'authorized list failed');
    $encoded = json_encode([$result, $output]);
    foreach (['OWN_TARGET', 'SHARED'] as $id) { carrier10043Assert(strpos($encoded, $id) !== false, "$id missing"); }
    foreach (['FOREIGN', 'TENANT_B', 'REG_SECRET_10043', 'ACCOUNT_SECRET_10043', 'GLOBAL_SECRET_10043', 'DIAL_SECRET_10043'] as $secret) { carrier10043Assert(strpos($encoded, $secret) === false, "$secret disclosed"); }
};
$cases['list derives aligned prefixes without exposing configuration'] = function () {
    $dialplans = [
        'exten => _91NXXXXXXXXX,1,Dial(SIP/SECRET_DIAL_ONE)' => '91',
        "exten => _9X.,1,Dial(SIP/SECRET_DIAL_TWO)\nexten => _123X.,1,NoOp()" => '9',
        '  EXTEN => _001nxx.,1,Dial(SIP/SECRET_DIAL_THREE)' => '001',
        'exten => _X.,1,Dial(SIP/SECRET_DIAL_FOUR)' => '',
        'exten => _9[0-9].,1,Dial(SIP/SECRET_DIAL_INVALID)' => '',
    ];
    $rows = []; $expected = []; $ids = [];
    foreach ($dialplans as $dialplan => $prefix) {
        $id = 'CARRIER_' . count($rows);
        $ids[] = $id; $expected[] = $prefix;
        $rows[] = ['carrier_id' => $id, 'carrier_name' => $id, 'server_ip' => '192.0.2.1', 'protocol' => 'SIP', 'active' => 'Y', 'user_group' => 'TENANT_A', 'dialplan_entry' => $dialplan, 'registration_string' => 'SECRET_REGISTRATION', 'account_entry' => 'SECRET_ACCOUNT', 'globals_string' => 'SECRET_GLOBALS'];
    }
    [$result, $output] = carrier10043Run('goGetAllCarriers', ['carriers' => $rows]);
    carrier10043Assert(($result['result'] ?? null) === 'success', 'list failed');
    carrier10043Assert(($result['carrier_id'] ?? null) === $ids, 'carrier order changed');
    carrier10043Assert(($result['dial_prefix'] ?? null) === $expected, 'derived prefixes missing or misaligned: ' . json_encode($result['dial_prefix'] ?? null));
    $encoded = json_encode([$result, $output]);
    foreach (['SECRET_DIAL_', 'SECRET_REGISTRATION', 'SECRET_ACCOUNT', 'SECRET_GLOBALS', 'dialplan_entry', 'registration_string', 'account_entry', 'globals_string'] as $secret) {
        carrier10043Assert(strpos($encoded, $secret) === false, "$secret disclosed");
    }
};
$cases['campaign consumers use derived prefixes'] = function () {
    foreach (['edittelephonycampaign.php' => '$carriers->dial_prefix[$i]', 'php/GetTelephonyCampaignModalData.php' => '$carriers->dial_prefix[$index]'] as $file => $expected) {
        $source = file_get_contents(__DIR__ . '/../' . $file);
        carrier10043Assert($source !== false && strpos($source, $expected) !== false, "$file does not use derived prefixes");
        carrier10043Assert(strpos($source, '$carriers->dialplan_entry') === false, "$file reads raw dialplan entries");
    }
};
$cases['detail respects ID even with same-group decoy and shared scope'] = function () {
    [$result] = carrier10043Run('goGetCarrierInfo', ['input' => ['carrier_id' => 'OWN_TARGET']]);
    carrier10043Assert(($result['result'] ?? null) === 'success', 'authorized detail failed');
    carrier10043Assert(($result['data']['carrier_id'] ?? null) === 'OWN_TARGET', 'detail returned a different carrier; check OR grouping');
    carrier10043Assert(strpos(json_encode($result['data']), 'ACCOUNT_SECRET_10043') !== false, 'authorized editor needs configuration');
};
$cases['foreign detail is denied despite spoofed request identity'] = function () {
    [$result, $output] = carrier10043Run('goGetCarrierInfo', ['input' => ['carrier_id' => 'FOREIGN', 'session_user' => 'other', 'log_user' => 'other', 'log_group' => 'TENANT_B']]);
    carrier10043Assert(($result['result'] ?? null) !== 'success', 'foreign detail succeeded');
    carrier10043Assert(strpos(json_encode([$result, $output]), 'ACCOUNT_SECRET_10043') === false, 'foreign configuration disclosed');
};
$cases['read-only detail does not disclose editor configuration'] = function () {
    [$result, $output] = carrier10043Run('goGetCarrierInfo', ['permissions' => ['carriers' => ['carriers_read' => 'R', 'carriers_update' => 'N']], 'input' => ['carrier_id' => 'OWN_TARGET']]);
    $encoded = json_encode([$result, $output]);
    foreach (['REG_SECRET_10043', 'ACCOUNT_SECRET_10043', 'GLOBAL_SECRET_10043', 'DIAL_SECRET_10043'] as $secret) { carrier10043Assert(strpos($encoded, $secret) === false, 'read-only detail disclosed ' . $secret); }
};
foreach (['goGetAllCarriers' => 'carriers_read', 'goGetCarrierInfo' => 'carriers_read'] as $action => $permission) {
    $cases["$action requires $permission"] = function () use ($action, $permission) {
        $permissions = ['carriers' => ['carriers_read' => 'R', 'carriers_update' => 'U']];
        $permissions['carriers'][$permission] = 'N';
        [$result] = carrier10043Run($action, ['permissions' => $permissions, 'input' => ['carrier_id' => 'OWN_TARGET']]);
        carrier10043Assert(($result['result'] ?? null) !== 'success', 'request without permission succeeded');
    };
    $cases["$action rejects unauthenticated invocation"] = function () use ($action) {
        [$result] = carrier10043Run($action, ['auth' => 0, 'input' => ['carrier_id' => 'OWN_TARGET']]);
        carrier10043Assert(($result['result'] ?? null) !== 'success', 'unauthenticated request succeeded');
    };
}
$failed = 0;
foreach ($cases as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($cases) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
