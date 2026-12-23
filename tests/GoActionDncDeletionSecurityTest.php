<?php
// Run with: php tests/GoActionDncDeletionSecurityTest.php
// Global deletion requires POST confirm_global_delete=1.
function dncExpect($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function error_handle($code, ...$args) { return 'Error ' . $code; }
function log_action(...$args) { $GLOBALS['dncLogs'][] = $args; }
function allowed_campaigns($group, $goDB, $astDB) {
    $GLOBALS['dncCampaignGroups'][] = $group;
    return $group === 'SALES' ? ['C1'] : ($group === 'ADMIN' ? ['C1', 'C2'] : ['C2']);
}
class DncDeletionDB {
    public $account = ['user' => 'api', 'user_level' => 9, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => 'secret'];
    public $conditions = [], $writes = [], $reads = [];
    public $count = 0;
    public $permission = 'D';
    public $deleteOutcomes = [], $rowCountQueries = [];
    private $pendingOutcome = null;
    public function escape($value) { return addslashes($value); }
    public function where($column, $value, $operator = '=') { $this->conditions[$column] = $value; return $this; }
    public function getRowCount() { return $this->count; }
    public function getOne($table, $columns = null) {
        $conditions = $this->conditions; $this->conditions = [];
        $this->reads[] = [$table, $conditions];
        if ($table === 'vicidial_users') {
            $row = $this->account && ($conditions['user'] ?? null) === $this->account['user'] ? $this->account : null;
            $this->count = $row ? 1 : 0;
            return $row;
        }
        if ($table === 'user_access_group') return ['permissions' => json_encode(['list' => ['list_delete' => $this->permission]])];
        if ($table === 'vicidial_campaigns') {
            $owners = ['C1' => 'SALES', 'C2' => 'OTHER'];
            $id = $conditions['campaign_id'] ?? '';
            return isset($owners[$id]) && ($conditions['user_group'] ?? null) === $owners[$id] ? ['campaign_id' => $id] : null;
        }
        if ($table === 'vicidial_user_groups') return ['allowed_campaigns' => ' C1 '];
        throw new RuntimeException('Unexpected lookup: ' . $table);
    }
    public function get($table, $limit = null, $columns = null) {
        $conditions = $this->conditions; $this->conditions = [];
        $this->reads[] = [$table, $conditions];
        if ($table === 'vicidial_dnc' || $table === 'vicidial_campaign_dnc') {
            $this->count = 1;
            return [['phone_number' => '15551234567', 'campaign_id' => $conditions['campaign_id'] ?? null]];
        }
        if ($table === 'vicidial_campaigns') { $this->count = 2; return [['campaign_id' => 'C1'], ['campaign_id' => 'C2']]; }
        throw new RuntimeException('Unexpected query: ' . $table);
    }
    public function delete($table, $limit = null) {
        if ($this->pendingOutcome !== null) throw new RuntimeException('ROW_COUNT was not queried immediately');
        $this->writes[] = [$table, $this->conditions]; $this->conditions = [];
        $outcome = $this->deleteOutcomes ? array_shift($this->deleteOutcomes) : 1;
        if ($outcome === 'delete_exception') throw new RuntimeException('Delete failed');
        if ($outcome === 'delete_false') return false;
        $this->pendingOutcome = $outcome;
        return true;
    }
    public function query($sql) {
        if ($sql !== 'SELECT ROW_COUNT() AS affected_rows' || $this->pendingOutcome === null) throw new RuntimeException('Unexpected row count query');
        $this->rowCountQueries[] = $sql;
        $outcome = $this->pendingOutcome; $this->pendingOutcome = null;
        if ($outcome === 'query_exception') throw new RuntimeException('Row count failed');
        if ($outcome === 'missing') return [];
        return [['affected_rows' => $outcome]];
    }
    public function getLastQuery() { return 'DELETE'; }
}
function runDncDeletion($request, $options = []) {
    $astDB = new DncDeletionDB(); $goDB = new DncDeletionDB(); $kamDB = null;
    if (isset($options['account'])) $astDB->account = array_merge($astDB->account, $options['account']);
    $goDB->permission = $options['permission'] ?? 'D';
    $astDB->deleteOutcomes = $options['delete_outcomes'] ?? [];
    $goUser = 'api'; $goPass = $options['pass'] ?? 'secret';
    $check_result = $options['checked'] ?? 1; $system_settings = ['pass_hash_enabled' => 0];
    $log_user = 'spoofed'; $session_user = 'spoofed'; $log_group = $options['log_group'] ?? 'ADMIN'; $log_ip = '127.0.0.1';
    $_REQUEST = array_merge(['stage' => 'DELETE', 'phone_numbers' => '15551234567', 'log_user' => 'spoofed', 'log_group' => 'ADMIN'], $request);
    $_POST = $options['post'] ?? [];
    $GLOBALS['dncLogs'] = []; $GLOBALS['dncCampaignGroups'] = []; $apiresults = null;
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goLists/goActionDNC.php');
    $source = preg_replace('~include_once\s*\(\s*__DIR__\s*\.\s*["\']/goAPI\.php["\']\s*\)\s*;~', '', $source);
    eval('?>' . $source);
    return [$apiresults, $astDB, $GLOBALS['dncLogs'], $GLOBALS['dncCampaignGroups']];
}
function dncDenied($result, $db, $label) {
    dncExpect(($result['result'] ?? null) !== 'success', $label . ': reported success');
    dncExpect($db->writes === [], $label . ': performed a deletion');
}
$tests = [];
foreach (['', 'R', 'W'] as $permission) {
    $tests['list deletion requires D permission ' . $permission] = function () use ($permission) {
        [$result, $db] = runDncDeletion(['campaign_id' => 'C1'], ['permission' => $permission]);
        dncDenied($result, $db, 'permission ' . $permission);
    };
}
foreach (['INTERNAL', ''] as $target) {
    $tests['global delete requires explicit confirmation ' . $target] = function () use ($target) {
        [$result, $db] = runDncDeletion(['campaign_id' => $target], ['account' => ['user_group' => 'ADMIN']]);
        dncDenied($result, $db, 'unconfirmed global delete');
    };
    $tests['non-admin cannot delete global DNC ' . $target] = function () use ($target) {
        [$result, $db] = runDncDeletion(['campaign_id' => $target], ['post' => ['confirm_global_delete' => '1']]);
        dncDenied($result, $db, 'spoofed admin global delete');
    };
}
$tests['global delete rejects request-only confirmation'] = function () {
    [$result, $db] = runDncDeletion(['campaign_id' => 'INTERNAL', 'confirm_global_delete' => '1'], ['account' => ['user_group' => 'ADMIN']]);
    dncDenied($result, $db, 'request-only confirmation');
};
$tests['global delete rejects lower level admin'] = function () {
    [$result, $db] = runDncDeletion(['campaign_id' => 'INTERNAL'], ['account' => ['user_group' => 'ADMIN', 'user_level' => 8], 'post' => ['confirm_global_delete' => '1']]);
    dncDenied($result, $db, 'lower level admin');
};
$tests['confirmed global delete by highest privileged admin'] = function () {
    [$result, $db, $logs] = runDncDeletion(['campaign_id' => 'INTERNAL'], ['account' => ['user_group' => 'ADMIN'], 'post' => ['confirm_global_delete' => '1']]);
    dncExpect(($result['result'] ?? null) === 'success', 'confirmed global delete failed');
    dncExpect(count($db->writes) === 1 && $db->writes[0][0] === 'vicidial_dnc' && ($db->writes[0][1]['phone_number'] ?? null) === '15551234567', 'global deletion not phone scoped');
    dncExpect(($logs[0][2] ?? null) === 'api' && ($logs[0][5] ?? null) === 'ADMIN', 'global audit identity not trusted');
};
$tests['cross-tenant campaign denied'] = function () {
    [$result, $db] = runDncDeletion(['campaign_id' => 'C2']);
    dncDenied($result, $db, 'foreign campaign');
};
$tests['allowed campaign uses authenticated identity'] = function () {
    [$result, $db, $logs, $groups] = runDncDeletion(['campaign_id' => 'C1']);
    dncExpect(($result['result'] ?? null) === 'success', 'authorized campaign delete failed');
    dncExpect(count($db->writes) === 1 && $db->writes[0][0] === 'vicidial_campaign_dnc' && ($db->writes[0][1]['campaign_id'] ?? null) === 'C1' && ($db->writes[0][1]['phone_number'] ?? null) === '15551234567', 'campaign deletion not scoped');
    dncExpect(($logs[0][2] ?? null) === 'api' && ($logs[0][5] ?? null) === 'SALES', 'audit identity was spoofed');
    dncExpect(!in_array('ADMIN', $groups, true), 'campaign permissions used spoofed group');
};
foreach (['campaign' => 'C1', 'global' => 'INTERNAL'] as $scope => $campaign) {
    foreach ([
        'zero rows' => [0, '10117', false],
        'delete returned false' => ['delete_false', '40001', false],
        'delete threw' => ['delete_exception', '40001', true],
        'row count threw' => ['query_exception', '40001', true],
        'row count missing' => ['missing', '40001', true],
        'row count invalid' => ['invalid', '40001', true],
        'negative row count' => [-1, '40001', true],
    ] as $label => [$outcome, $code, $unknown]) {
        foreach ([0, 1] as $priorSuccesses) {
            $tests["$scope $label after $priorSuccesses successful deletes"] = function () use ($campaign, $outcome, $code, $unknown, $priorSuccesses) {
                $outcomes = $priorSuccesses ? [1, $outcome, 1] : [$outcome, 1];
                $options = ['delete_outcomes' => $outcomes];
                if ($campaign === 'INTERNAL') {
                    $options['account'] = ['user_group' => 'ADMIN'];
                    $options['post'] = ['confirm_global_delete' => '1'];
                }
                [$result, $db, $logs] = runDncDeletion([
                    'campaign_id' => $campaign,
                    'phone_numbers' => "15551234567\r\n15551234568\r\n15551234569",
                ], $options);
                dncExpect(($result['code'] ?? null) === $code && ($result['result'] ?? null) !== 'success', 'incorrect failure result');
                dncExpect(($result['deleted_count'] ?? null) === $priorSuccesses, 'incorrect deleted count');
                dncExpect(($result['partial'] ?? null) === ($priorSuccesses > 0 || $unknown), 'incorrect partial flag');
                dncExpect(($result['outcome_unknown'] ?? null) === $unknown, 'incorrect unknown-outcome flag');
                dncExpect(count($db->writes) === $priorSuccesses + 1, 'did not stop at first failure');
                dncExpect(count($logs) === $priorSuccesses, 'logged unverified deletion or omitted successful deletion');
                dncExpect(count($db->rowCountQueries) === $priorSuccesses + (in_array($outcome, ['delete_false', 'delete_exception'], true) ? 0 : 1), 'incorrect row-count query count');
                if ($priorSuccesses) dncExpect(strpos($logs[0][4], '15551234567') !== false, 'audit logged wrong phone number');
            };
        }
    }
}
foreach ([['checked' => 0], ['pass' => 'wrong'], ['account' => ['user_group' => '']]] as $index => $options) {
    $tests['invalid identity ' . $index] = function () use ($options) {
        [$result, $db] = runDncDeletion(['campaign_id' => 'C1'], $options);
        dncDenied($result, $db, 'invalid identity');
    };
}
$failures = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failures++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
if ($failures) exit(1);
echo "DNC deletion security tests passed\n";
