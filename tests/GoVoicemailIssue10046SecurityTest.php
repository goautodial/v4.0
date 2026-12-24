<?php
// Run with: php tests/GoVoicemailIssue10046SecurityTest.php
// Handler-level tests isolate the dispatcher; they do not exercise HTTP authentication.
function vmAssert($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
function go_get_groupid($user, $db) { return $user === 'manager' ? 'TENANT_A' : 'TENANT_B'; }
function checkIfTenant($group, $db) { return true; }
function log_action(...$args) { $GLOBALS['vmLogs'][] = $args; return 1; }
function rebuildconfQuery($db) { $GLOBALS['vmRebuilds']++; }
function error_handle(...$args) { return 'error'; }

class VoicemailFixtureDB {
    public $tables, $conditions = [], $writes = [], $count = 0, $tenantFailure = '', $lastError = '';
    public function __construct($tables) { $this->tables = $tables; }
    public function escape($value) { return $value; }
    public function where($key, $value, $op = '=') { $this->conditions[] = ['AND', $key, $value, strtoupper($op)]; return $this; }
    public function orWhere($key, $value, $op = '=') { $this->conditions[] = ['OR', $key, $value, strtoupper($op)]; return $this; }
    public function orderBy(...$args) { return $this; }
    private function matches($row, $conditions) {
        // MysqliDb combines consecutive OR clauses with their preceding predicate.
        $groups = [];
        foreach ($conditions as [$join, $key, $value, $op]) {
            if (preg_match('/^\s*\(\s*user_group\s*=\s*\?\s+OR\s+user_group\s*=\s*\?\s*\)\s*$/i', $key)) {
                $groups[] = in_array((string) ($row['user_group'] ?? ''), array_map('strval', $value), true);
                continue;
            }
            $key = substr(strrchr('.' . $key, '.'), 1);
            $actual = $row[$key] ?? null;
            if ($op === 'IN' || $op === 'NOT IN') {
                $match = in_array((string) $actual, array_map('strval', (array) $value), true);
                if ($op === 'NOT IN') { $match = !$match; }
            } else { $match = $actual !== null && (string) $actual === (string) $value; }
            if ($join === 'OR' && $groups) { $groups[count($groups) - 1] = end($groups) || $match; }
            else { $groups[] = $match; }
        }
        return !in_array(false, $groups, true);
    }
    public function get($table, $limit = null, $columns = '*') {
        $conditions = $this->conditions; $this->conditions = [];
        $table = explode(' ', $table)[0];
        $this->lastError = '';
        if ($table === 'go_multi_tenant' && $this->tenantFailure !== '') {
            if ($this->tenantFailure === 'throw') { throw new RuntimeException('tenant lookup failed'); }
            $this->lastError = 'tenant lookup failed';
            return $this->tenantFailure === 'null' ? null : [];
        }
        if (!array_key_exists($table, $this->tables)) { throw new RuntimeException('Unexpected table ' . $table); }
        $rows = array_values(array_filter($this->tables[$table], function ($row) use ($conditions) { return $this->matches($row, $conditions); }));
        if (is_numeric($limit) && (int) $limit > 0) { $rows = array_slice($rows, 0, (int) $limit); }
        $this->count = count($rows); return $rows;
    }
    public function getOne($table, $columns = '*') { $rows = $this->get($table, 1, $columns); return $rows[0] ?? null; }
    public function getValue($table, $column, $limit = null) { $row = $this->getOne($table, $column); return $row[$column] ?? null; }
    public function getRowCount() { return $this->count; }
    public function getLastError() { return $this->lastError; }
    public function insert($table, $data) { $this->writes[] = ['insert', $table, $data]; $this->tables[$table][] = $data; return 1; }
    public function update($table, $data) {
        $conditions = $this->conditions; $this->conditions = []; $this->writes[] = ['update', $table, $data, $conditions]; $this->count = 0;
        foreach ($this->tables[$table] as &$row) { if ($this->matches($row, $conditions)) { $row = array_merge($row, $data); $this->count++; } }
        unset($row); return true;
    }
    public function delete($table) {
        $conditions = $this->conditions; $this->conditions = []; $this->writes[] = ['delete', $table, $conditions]; $this->count = 0;
        foreach ($this->tables[$table] as $i => $row) { if ($this->matches($row, $conditions)) { unset($this->tables[$table][$i]); $this->count++; } }
        $this->tables[$table] = array_values($this->tables[$table]); return true;
    }
    // Simulate a database driver whose last query contains literal secret values.
    public function getLastQuery() { return "UPDATE vicidial_voicemail SET pass='NEW_SECRET_10046'"; }
}
function runVoicemail($action, $options = []) {
    $base = ['pass' => 'OLD_SECRET_10046', 'fullname' => 'Mailbox', 'email' => 'box@example.org', 'active' => 'Y', 'messages' => 0, 'old_messages' => 0, 'delete_vm_after_email' => 'N', 'voicemail_greeting' => ''];
    $astDB = new VoicemailFixtureDB(['vicidial_voicemail' => [
        array_merge($base, ['voicemail_id' => '101', 'user_group' => 'TENANT_A']),
        array_merge($base, ['voicemail_id' => '202', 'user_group' => 'TENANT_B']),
        array_merge($base, ['voicemail_id' => '303', 'user_group' => '---ALL---']),
    ], 'vicidial_users' => [
        ['user' => 'manager', 'user_id' => 1, 'user_group' => 'TENANT_A', 'user_level' => 9, 'active' => 'Y'],
        ['user' => 'other', 'user_id' => 2, 'user_group' => 'TENANT_B', 'user_level' => 9, 'active' => 'Y'],
    ], 'vicidial_user_groups' => [['user_group' => 'TENANT_A'], ['user_group' => 'TENANT_B']], 'system_settings' => [['pass_hash_enabled' => 0]]]);
    $goDB = new VoicemailFixtureDB(['users' => [['name' => 'manager', 'userid' => 1, 'user_group' => 'TENANT_A']], 'user_access_group' => [['user_group' => 'TENANT_A', 'permissions' => json_encode(['voicemail' => ['voicemail_read' => 'R', 'voicemail_create' => 'C', 'voicemail_update' => 'U', 'voicemail_delete' => 'D']])]]]);
    $astDB->tables['vicidial_users'][0] = array_merge($astDB->tables['vicidial_users'][0], $options['user'] ?? []);
    $goDB->tables['go_multi_tenant'] = $options['tenants'] ?? [];
    $goDB->tenantFailure = $options['tenantFailure'] ?? '';
    if (array_key_exists('permissions', $options)) {
        $goDB->tables['user_access_group'] = [['user_group' => $astDB->tables['vicidial_users'][0]['user_group'], 'permissions' => json_encode($options['permissions'])]];
    }
    $goUser = 'manager'; $goPass = 'API_SECRET_10046'; $session_user = $options['session'] ?? 'manager';
    $check_result = $options['auth'] ?? 1; $auth = $check_result; $allowedAPIAccess = $options['access'] ?? 1;
    // The dispatcher derives audit identity from the trusted session, not request fields.
    $log_user = $session_user; $log_group = go_get_groupid($session_user, $astDB); $log_ip = '127.0.0.1';
    $input = array_merge(['voicemail_id' => '101', 'pass' => 'NEW_SECRET_10046', 'fullname' => 'Updated', 'email' => 'box@example.org', 'active' => 'Y', 'user_group' => 'TENANT_A'], $options['input'] ?? []);
    $_SERVER['REQUEST_METHOD'] = $options['method'] ?? 'POST';
    $_POST = $_SERVER['REQUEST_METHOD'] === 'POST' ? $input : [];
    $_GET = array_merge($_SERVER['REQUEST_METHOD'] === 'GET' ? $input : [], $options['get'] ?? []);
    $_REQUEST = array_merge($_GET, $_POST);
    $GLOBALS['vmLogs'] = []; $GLOBALS['vmRebuilds'] = 0;
    $path = __DIR__ . '/../goAPIv2/goVoicemails/' . $action . '.php';
    $source = file_get_contents($path);
    $source = preg_replace('~include_once\s*\(\s*__DIR__\s*\.\s*["\']/goAPI\.php["\']\s*\)\s*;~', '', $source);
    $source = str_replace('__DIR__', var_export(dirname(realpath($path)), true), $source);
    $apiresults = null; $APIResult = null;
    ob_start();
    try { eval('?>' . $source); } finally { $output = ob_get_clean(); }
    return [$apiresults ?? $APIResult, $astDB, $goDB, $GLOBALS['vmLogs'], $GLOBALS['vmRebuilds'], $output];
}

$cases = [];
foreach (['goGetAllVoicemails', 'goGetVoicemailInfo', 'goAddVoicemail', 'goEditVoicemail', 'goDeleteVoicemail', 'goCheckVoicemail'] as $action) {
    $cases["$action rejects unauthenticated direct invocation"] = function () use ($action) {
        [$result, $ast, $go, $logs, $rebuilds] = runVoicemail($action, ['auth' => 0, 'input' => ['voicemail_id' => '404']]);
        vmAssert(($result['result'] ?? null) !== 'success', 'unauthenticated request succeeded');
        vmAssert(!$ast->writes && !$go->writes && !$logs && !$rebuilds, 'unauthenticated request caused side effects');
    };
}
$cases['list is scoped and redacted despite forged identity'] = function () {
    [$result] = runVoicemail('goGetAllVoicemails', ['log_user' => 'other', 'log_group' => 'TENANT_B', 'input' => ['session_user' => 'other', 'log_user' => 'other', 'log_group' => 'TENANT_B']]);
    vmAssert(($result['result'] ?? null) === 'success', 'owner list failed');
    $encoded = json_encode($result);
    vmAssert(strpos($encoded, '101') !== false, 'owner mailbox missing');
    vmAssert(strpos($encoded, '202') === false && strpos($encoded, 'TENANT_B') === false, 'foreign mailbox disclosed');
    vmAssert(strpos($encoded, 'OLD_SECRET_10046') === false && strpos($encoded, '"pass"') === false, 'mailbox password disclosed');
};
$cases['detail is redacted'] = function () {
    [$result] = runVoicemail('goGetVoicemailInfo');
    vmAssert(($result['result'] ?? null) === 'success', 'owner detail failed');
    $encoded = json_encode($result);
    vmAssert(strpos($encoded, '101') !== false, 'owner mailbox missing');
    vmAssert(strpos($encoded, 'OLD_SECRET_10046') === false && strpos($encoded, '"pass"') === false, 'mailbox password disclosed');
};
$cases['foreign detail is not disclosed'] = function () {
    [$result] = runVoicemail('goGetVoicemailInfo', ['log_user' => 'other', 'log_group' => 'TENANT_B', 'input' => ['voicemail_id' => '202']]);
    vmAssert(($result['result'] ?? null) !== 'success', 'foreign detail disclosed');
    vmAssert(strpos(json_encode($result), 'OLD_SECRET_10046') === false, 'password disclosed');
};
foreach (['goEditVoicemail', 'goDeleteVoicemail'] as $action) {
    foreach (['202' => 'foreign', '303' => 'shared'] as $id => $label) {
        $cases["$action cannot change $label mailbox"] = function () use ($action, $id) {
            [$result, $ast, $go, $logs, $rebuilds] = runVoicemail($action, ['log_user' => 'other', 'log_group' => 'TENANT_B', 'input' => ['voicemail_id' => (string) $id]]);
            vmAssert(($result['result'] ?? null) !== 'success', 'unauthorized mutation succeeded');
            vmAssert(!$ast->writes && !$go->writes && !$logs && !$rebuilds, 'unauthorized mutation caused side effects');
        };
    }
}
foreach (['GET method' => ['method' => 'GET'], 'query-string PIN' => ['get' => ['pass' => 'NEW_SECRET_10046']]] as $label => $options) {
    $cases["edit rejects $label"] = function () use ($options) {
        [$result, $ast, $go, $logs, $rebuilds] = runVoicemail('goEditVoicemail', $options);
        vmAssert(($result['result'] ?? null) !== 'success', 'invalid PIN request succeeded');
        vmAssert(!$ast->writes && !$go->writes && !$logs && !$rebuilds, 'invalid PIN request caused side effects');
    };
}
foreach (['GET creation' => ['method' => 'GET'], 'POST with query-string PIN' => ['get' => ['pass' => 'QUERY_SECRET_10046']]] as $label => $options) {
    $cases["add rejects $label"] = function () use ($options) {
        $options['input'] = ['voicemail_id' => '404'];
        [$result, $ast, $go, $logs, $rebuilds] = runVoicemail('goAddVoicemail', $options);
        vmAssert(($result['result'] ?? null) !== 'success', 'invalid creation request succeeded');
        vmAssert(!$ast->writes && !$go->writes && !$logs && !$rebuilds, 'invalid creation request caused side effects');
    };
}
$cases['add accepts authorized POST and stores body PIN'] = function () {
    [$result, $ast, $go, $logs, $rebuilds, $output] = runVoicemail('goAddVoicemail', ['input' => ['voicemail_id' => '404']]);
    vmAssert(($result['result'] ?? null) === 'success', 'authorized creation failed');
    vmAssert(count($ast->writes) === 1 && $ast->writes[0][0] === 'insert' && $ast->writes[0][1] === 'vicidial_voicemail', 'expected one voicemail insert');
    $insert = $ast->writes[0][2];
    vmAssert(($insert['voicemail_id'] ?? null) === '404' && ($insert['user_group'] ?? null) === 'TENANT_A' && ($insert['pass'] ?? null) === 'NEW_SECRET_10046', 'incorrect mailbox or body PIN inserted');
    vmAssert(!$go->writes && count($logs) === 1 && $rebuilds === 1, 'unexpected creation side effects');
    vmAssert(strpos(json_encode([$result, $logs, $output]), 'NEW_SECRET_10046') === false, 'PIN disclosed');
};
$cases['cannot create mailbox in another tenant'] = function () {
    [$result, $ast, $go, $logs, $rebuilds] = runVoicemail('goAddVoicemail', ['input' => ['voicemail_id' => '404', 'user_group' => 'TENANT_B']]);
    vmAssert(($result['result'] ?? null) !== 'success', 'foreign creation succeeded');
    vmAssert(!$ast->writes && !$go->writes && !$logs && !$rebuilds, 'foreign creation caused side effects');
};
foreach (['goAddVoicemail', 'goEditVoicemail'] as $action) {
    $cases["$action never logs secrets"] = function () use ($action) {
        [$result, $ast, $go, $logs, $rebuilds, $output] = runVoicemail($action, ['log_user' => 'other', 'log_group' => 'TENANT_B', 'input' => ['voicemail_id' => $action === 'goAddVoicemail' ? '404' : '101', 'session_user' => 'other', 'log_user' => 'other', 'log_group' => 'TENANT_B']]);
        vmAssert(($result['result'] ?? null) === 'success', 'authorized mutation failed');
        vmAssert(count($logs) > 0, 'missing audit log');
        $exposed = json_encode([$logs, $result, $output]);
        foreach (['NEW_SECRET_10046', 'OLD_SECRET_10046', 'API_SECRET_10046'] as $secret) { vmAssert(strpos($exposed, $secret) === false, 'secret exposed in log or response'); }
        foreach ($logs as $log) { vmAssert(($log[2] ?? null) === 'manager' && ($log[5] ?? null) === 'TENANT_A', 'incorrect audit identity'); }
    };
}
foreach (['goAddVoicemail' => ['voicemail_create', 'C', '404'], 'goDeleteVoicemail' => ['voicemail_delete', 'D', '101']] as $action => [$permission, $value, $id]) {
    $cases["$action requires its own permission independently"] = function () use ($action, $permission, $value, $id) {
        $options = ['input' => ['voicemail_id' => $id], 'permissions' => ['voicemail' => [$permission => $value]]];
        [$result, $ast] = runVoicemail($action, $options);
        vmAssert(($result['result'] ?? null) === 'success' && count($ast->writes) === 1, 'dedicated permission did not authorize operation');
        foreach ([['voicemail_update' => 'U'], [$permission => 'U'], []] as $permissions) {
            $options['permissions'] = ['voicemail' => $permissions];
            [$result, $ast, $go, $logs, $rebuilds] = runVoicemail($action, $options);
            vmAssert(($result['result'] ?? null) !== 'success' && !$ast->writes && !$go->writes && !$logs && !$rebuilds, 'missing or incorrect permission authorized operation');
        }
    };
    $cases["$action dedicated permission remains tenant scoped"] = function () use ($action, $permission, $value) {
        $input = $action === 'goAddVoicemail' ? ['voicemail_id' => '404', 'user_group' => 'TENANT_B'] : ['voicemail_id' => '202'];
        [$result, $ast, $go, $logs, $rebuilds] = runVoicemail($action, ['permissions' => ['voicemail' => [$permission => $value]], 'input' => $input]);
        vmAssert(($result['result'] ?? null) !== 'success' && !$ast->writes && !$go->writes && !$logs && !$rebuilds, 'dedicated permission bypassed tenant scope');
    };
}
$global = ['user' => ['user_group' => 'ADMIN'], 'permissions' => []];
$cases['global administrator can list and inspect foreign mailboxes without voicemail permission'] = function () use ($global) {
    [$list] = runVoicemail('goGetAllVoicemails', $global);
    vmAssert(($list['result'] ?? null) === 'success' && in_array('202', $list['voicemail_id'], true), 'global list missing foreign mailbox');
    [$detail] = runVoicemail('goGetVoicemailInfo', array_merge($global, ['input' => ['voicemail_id' => '202']]));
    vmAssert(($detail['result'] ?? null) === 'success' && !isset($detail['data']['pass']), 'global detail failed or exposed PIN');
    [$check] = runVoicemail('goCheckVoicemail', array_merge($global, ['input' => ['voicemail_id' => '202']]));
    vmAssert(($check['result'] ?? null) !== 'success', 'global duplicate check missed foreign mailbox');
};
$cases['global administrator creates in selected existing group'] = function () use ($global) {
    [$result, $ast] = runVoicemail('goAddVoicemail', array_merge($global, ['input' => ['voicemail_id' => '404', 'user_group' => 'TENANT_B']]));
    vmAssert(($result['result'] ?? null) === 'success' && ($ast->writes[0][2]['user_group'] ?? null) === 'TENANT_B', 'selected group not used');
    [$result, $ast] = runVoicemail('goAddVoicemail', array_merge($global, ['input' => ['voicemail_id' => '404', 'user_group' => 'MISSING']]));
    vmAssert(($result['result'] ?? null) !== 'success' && !$ast->writes, 'nonexistent group accepted');
};
foreach (['goEditVoicemail', 'goDeleteVoicemail'] as $action) {
    $cases["global administrator can $action foreign mailbox"] = function () use ($global, $action) {
        [$result, $ast] = runVoicemail($action, array_merge($global, ['input' => ['voicemail_id' => '202']]));
        vmAssert(($result['result'] ?? null) === 'success' && count($ast->writes) === 1, 'global mutation failed');
    };
}
foreach (['tenant' => ['tenants' => [['tenant_id' => 'ADMIN']]], 'query error' => ['tenantFailure' => 'error'], 'null result' => ['tenantFailure' => 'null'], 'exception' => ['tenantFailure' => 'throw']] as $name => $option) {
    $cases["ADMIN $name cannot gain global access"] = function () use ($global, $option) {
        $options = array_merge($global, $option, ['permissions' => ['voicemail' => ['voicemail_read' => 'R', 'voicemail_create' => 'C', 'voicemail_update' => 'U', 'voicemail_delete' => 'D']]]);
        [$list] = runVoicemail('goGetAllVoicemails', $options);
        vmAssert(!in_array('202', $list['voicemail_id'] ?? [], true), 'foreign mailbox disclosed');
        [$result, $ast] = runVoicemail('goAddVoicemail', array_merge($options, ['input' => ['voicemail_id' => '404', 'user_group' => 'TENANT_B']]));
        vmAssert(($result['result'] ?? null) !== 'success' && !$ast->writes, 'foreign creation permitted');
    };
}
foreach (['tenant' => ['user_group' => 'TENANT_A'], 'non-ADMIN' => ['user_group' => 'TENANT_B'], 'inactive ADMIN' => ['user_group' => 'ADMIN', 'active' => 'N'], 'level 8 ADMIN' => ['user_group' => 'ADMIN', 'user_level' => 8]] as $name => $user) {
    $cases["$name needs authorization"] = function () use ($user) {
        [$result, $ast] = runVoicemail('goAddVoicemail', ['user' => $user, 'permissions' => [], 'input' => ['voicemail_id' => '404', 'user_group' => $user['user_group']]]);
        vmAssert(($result['result'] ?? null) !== 'success' && !$ast->writes, 'unauthorized creation succeeded');
    };
}
$failed = 0;
foreach ($cases as $name => $case) {
    try { $case(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: " . $e->getMessage() . "\n"; }
}
echo count($cases) . ' cases, ' . $failed . " failed\n";
exit($failed ? 1 : 0);
