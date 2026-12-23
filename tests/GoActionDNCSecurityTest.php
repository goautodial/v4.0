<?php
// Run with: php tests/GoActionDNCSecurityTest.php
function error_handle($code, $detail = '') { return 'Error ' . $code; }
function log_action(...$args) { $GLOBALS['dncAudit'][] = $args; return 1; }
function expectDNC($condition, $message) { if (!$condition) throw new RuntimeException($message); }
class DNCDB {
    public $account = ['user' => 'api', 'user_level' => 8, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $permissions = '{"list":{"list_delete":"D"}}';
    public $conditions = [], $deletes = [], $count = 0, $outcomes = [], $lastOutcome = 1;
    public function escape($value) { return $value; }
    public function where($column, $value, $operator = '=') { $this->conditions[$column] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $c = $this->conditions; $this->conditions = [];
        if ($table === 'vicidial_users') return ($c['user'] ?? '') === $this->account['user'] ? $this->account : null;
        if ($table === 'user_access_group') return ['permissions' => $this->permissions];
        if ($table === 'vicidial_campaigns') return ($c['campaign_id'] ?? '') === 'C1' && ($c['user_group'] ?? '') === 'SALES' ? ['campaign_id' => 'C1'] : null;
        throw new RuntimeException('Unexpected getOne: ' . $table);
    }
    public function get($table, $limit = null, $columns = null) { $this->conditions = []; $this->count = 1; return [['phone_number' => '123']]; }
    public function delete($table) {
        $this->deletes[] = [$table, $this->conditions]; $this->conditions = [];
        $this->lastOutcome = $this->outcomes ? array_shift($this->outcomes) : 1;
        if ($this->lastOutcome === 'exception') throw new RuntimeException('test failure');
        return $this->lastOutcome !== false;
    }
    public function query($sql) {
        expectDNC($sql === 'SELECT ROW_COUNT() AS affected_rows', 'Unexpected query');
        return $this->lastOutcome === 'unknown' ? null : [['affected_rows' => $this->lastOutcome]];
    }
    public function getLastQuery() { return 'secret SQL'; }
}
function runDNC($request, $options = []) {
    $astDB = new DNCDB(); $goDB = new DNCDB();
    $astDB->account = array_merge($astDB->account, $options['account'] ?? []);
    $goDB->permissions = $options['permissions'] ?? $goDB->permissions;
    $astDB->outcomes = $options['outcomes'] ?? [];
    $GLOBALS['dncAudit'] = [];
    $_SERVER['REMOTE_ADDR'] = '192.0.2.42';
    $goUser = 'api'; $goPass = $options['pass'] ?? 'secret';
    $check_result = $options['checked'] ?? 1; $system_settings = $options['settings'] ?? ['pass_hash_enabled' => 0];
    $log_user = 'spoof'; $log_group = 'ADMIN'; $log_ip = ''; $apiresults = null;
    $_REQUEST = array_merge(['stage' => 'DELETE', 'campaign_id' => 'C1', 'phone_numbers' => '123'], $request);
    $_POST = $options['post'] ?? [];
    include __DIR__ . '/../goAPIv2/goLists/goActionDNC.php';
    return [$apiresults, $astDB, $log_user, $log_group];
}
foreach ([['pass' => 'wrong'], ['checked' => 0], ['settings' => []], ['account' => ['user_level' => 7]], ['account' => ['user_group' => '']], ['permissions' => '{"list":{"list_delete":"N"}}'], ['permissions' => 'invalid']] as $options) {
    [$result, $db] = runDNC([], $options);
    expectDNC(($result['code'] ?? '') === '10001' && !$db->deletes, 'Unauthorized account deleted DNC');
}
[$result, $db, $user, $group] = runDNC([]);
expectDNC(($result['result'] ?? '') === 'success' && $user === 'api' && $group === 'SALES' && ($db->deletes[0][1]['campaign_id'] ?? '') === 'C1', 'Authorized campaign deletion failed');
foreach (['C2', 'INTERNAL', ''] as $campaign) {
    [$result, $db] = runDNC(['campaign_id' => $campaign], ['post' => ['confirm_global_delete' => '1']]);
    expectDNC(!$db->deletes, 'Cross-group or global deletion accepted');
}
$admin = ['user_group' => 'ADMIN', 'user_level' => 9];
foreach ([[], ['post' => ['confirm_global_delete' => '1'], 'account' => ['user_group' => 'ADMIN', 'user_level' => 8]]] as $options) {
    $options['account'] = $options['account'] ?? $admin;
    [$result, $db] = runDNC(['campaign_id' => 'INTERNAL'], $options);
    expectDNC(!$db->deletes, 'Global deletion lacked level or confirmation');
}
foreach (['INTERNAL', ''] as $campaign) {
    [$result, $db] = runDNC(['campaign_id' => $campaign], ['account' => $admin, 'post' => ['confirm_global_delete' => '1']]);
    expectDNC(($result['result'] ?? '') === 'success' && ($db->deletes[0][0] ?? '') === 'vicidial_dnc', 'Confirmed global deletion failed');
}
$hash = password_hash('secret', PASSWORD_BCRYPT);
foreach (['secret', $hash] as $pass) {
    [$result] = runDNC([], ['pass' => $pass, 'settings' => ['pass_hash_enabled' => 1], 'account' => ['pass_hash' => $hash]]);
    expectDNC(($result['result'] ?? '') === 'success', 'Valid bcrypt credential rejected');
}
foreach ([
    ['outcomes' => [0, 1], 'count' => 0, 'partial' => false, 'code' => '10117'],
    ['outcomes' => [false, 1], 'count' => 0, 'partial' => false, 'code' => '40001'],
    ['outcomes' => [1, 0, 1], 'count' => 1, 'partial' => true, 'code' => '10117'],
    ['outcomes' => [1, false, 1], 'count' => 1, 'partial' => true, 'code' => '40001'],
    ['outcomes' => ['unknown', 1], 'count' => 0, 'partial' => true, 'code' => '40001'],
    ['outcomes' => ['exception', 1], 'count' => 0, 'partial' => true, 'code' => '40001'],
] as $case) {
    [$result, $db] = runDNC(['phone_numbers' => "123\r\n456\r\n789", 'log_ip' => 'spoofed'], $case);
    expectDNC(($result['code'] ?? '') === $case['code'] && ($result['deleted_count'] ?? null) === $case['count'] && ($result['partial'] ?? null) === $case['partial'], 'Failure or partial batch not reported');
    expectDNC(count($db->deletes) === $case['count'] + 1 && count($GLOBALS['dncAudit']) === $case['count'], 'Failure did not stop batch or audit was incorrect');
    foreach ($GLOBALS['dncAudit'] as $entry) expectDNC($entry[3] === '192.0.2.42' && count($entry) === 6, 'Audit IP spoofed or SQL exposed');
}
[$result] = runDNC(['phone_numbers' => "123\r\n456", 'log_ip' => 'spoofed']);
expectDNC(($result['result'] ?? '') === 'success' && count($GLOBALS['dncAudit']) === 2 && $GLOBALS['dncAudit'][0][3] === '192.0.2.42' && count($GLOBALS['dncAudit'][0]) === 6, 'Successful batch audit incorrect');
$path = __DIR__ . '/../goAPIv2/goLists/goActionDNC.php';
expectDNC(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)) === 'Direct access denied', 'Direct execution accepted');
echo "DNC security tests passed\n";
