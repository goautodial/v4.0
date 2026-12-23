<?php
// Run with: php tests/GoUpdateCampaignGoogleSheetIssue10058Test.php
function sheetExpect($condition, $message) { if (!$condition) throw new RuntimeException($message); }

function log_action(...$args) { $GLOBALS['sheetLogs'][] = $args; }
class SheetDB {
    public $account = ['user' => 'alice', 'user_level' => 8, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $row = ['campaign_id' => 'OWN', 'google_sheet_ids' => 'old'];
    public $permissions = ['SALES' => '{"campaign":{"campaign_update":"U"}}', 'OTHER' => '{"campaign":{"campaign_update":"U"}}', 'ADMIN' => '{"campaign":{"campaign_update":"U"}}'];
    public $campaigns = ['OWN' => 'SALES', 'OTHER' => 'OTHER'];
    public $tenants = [];
    public $tenantFailure = false;
    public $tenantError = false;
    public $permissionFailure = false;
    public $conditions = [];
    public $writes = [];
    public $ok = true;
    public $affected = 1;
    public $disappear = false;
    public function where($key, $value) { $this->conditions[$key] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $c = $this->conditions; $this->conditions = [];
        if ($table === 'vicidial_users') return $c['user'] === $this->account['user'] ? $this->account : null;
        if ($table === 'user_access_group') {
            if ($this->permissionFailure) throw new RuntimeException('Permission lookup failed');
            return isset($this->permissions[$c['user_group']]) ? ['permissions' => $this->permissions[$c['user_group']]] : null;
        }
        if ($table === 'vicidial_campaigns') {
            $owner = $this->campaigns[$c['campaign_id']] ?? null;
            return $owner !== null && (!isset($c['user_group']) || $c['user_group'] === $owner) ? ['campaign_id' => $c['campaign_id']] : null;
        }
        if ($table === 'go_campaigns') return $this->row && $c['campaign_id'] === $this->row['campaign_id'] ? $this->row : null;
        throw new RuntimeException('Unexpected table');
    }
    public function get($table, $limit = null, $columns = null) {
        $c = $this->conditions; $this->conditions = [];
        if ($table !== 'go_multi_tenant') throw new RuntimeException('Unexpected table');
        if ($this->tenantFailure) return null;
        return in_array($c['tenant_id'], $this->tenants, true) ? [['tenant_id' => $c['tenant_id']]] : [];
    }
    public function getLastError() { return $this->tenantError ? 'database error' : ''; }
    public function update($table, $data, $limit = null) {
        $this->writes[] = [$table, $data, $this->conditions, $limit]; $this->conditions = [];
        if ($this->disappear) $this->row = null;
        elseif ($this->ok && $this->affected) $this->row['google_sheet_ids'] = $data['google_sheet_ids'];
        return $this->ok;
    }
    public function getLastQuery() { return 'UPDATE'; }
    public function getRowCount() { return $this->affected; }
}
function sheetRun($options = []) {
    $astDB = new SheetDB(); $goDB = new SheetDB();
    foreach (($options['account'] ?? []) as $key => $value) $astDB->account[$key] = $value;
    foreach (($options['db'] ?? []) as $key => $value) $goDB->$key = $value;
    foreach (($options['ast'] ?? []) as $key => $value) $astDB->$key = $value;
    $goUser = 'alice'; $goPass = $options['pass'] ?? 'secret'; $check_result = $options['checked'] ?? 1;
    $system_settings = ['pass_hash_enabled' => $options['hashed'] ?? 0];
    $_REQUEST = $options['request'] ?? ['campaign_id' => 'OWN', 'google_sheet_ids' => "a'b\\c", 'log_user' => 'attacker', 'log_group' => 'ADMIN', 'hostname' => 'fake'];
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1'; $GLOBALS['sheetLogs'] = [];
    include __DIR__ . '/../goAPIv2/goCampaigns/goUpdateCampaignGoogleSheet.php';
    return [$apiresults, $goDB->writes, $GLOBALS['sheetLogs']];
}
$path = __DIR__ . '/../goAPIv2/goCampaigns/goUpdateCampaignGoogleSheet.php';
sheetExpect(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)) === 'Direct access denied', 'Direct invocation must be denied');
foreach ([
    ['checked' => 0], ['pass' => 'wrong'], ['account' => ['user_level' => 7]],
    ['account' => ['user_group' => 'OTHER']], ['account' => ['user_group' => '']],
    ['request' => ['campaign_id' => 'OTHER', 'google_sheet_ids' => 'x']],
    ['request' => ['campaign_id' => ['OWN'], 'google_sheet_ids' => 'x']],
    ['request' => ['campaign_id' => 'OWN', 'google_sheet_ids' => ['x']]],
    ['db' => ['row' => null]],
    ['db' => ['permissions' => []]],
    ['db' => ['permissions' => ['SALES' => 'invalid json']]],
    ['db' => ['permissions' => ['SALES' => '{}']]],
    ['db' => ['permissions' => ['SALES' => '{"campaign":{"campaign_update":"N"}}']]],
    ['db' => ['permissions' => ['SALES' => '{"campaign":{"campaign_update":"u"}}']]],
    ['db' => ['permissions' => ['ADMIN' => '{"campaign":{"campaign_update":"U"}}']]],
    ['db' => ['permissionFailure' => true]],
    ['account' => ['user_group' => 'ADMIN'], 'db' => ['permissions' => ['ADMIN' => '{"campaign":{"campaign_update":"N"}}']]],
    ['account' => ['user_group' => 'ADMIN'], 'db' => ['tenantFailure' => true]],
    ['account' => ['user_group' => 'ADMIN'], 'db' => ['tenantError' => true]],
    ['account' => ['user_group' => 'ADMIN'], 'db' => ['tenants' => ['ADMIN']]],
] as $case) {
    [$result, $writes, $logs] = sheetRun($case);
    sheetExpect($result['result'] !== 'success' && !$writes && !$logs, 'Unauthorized or invalid request wrote data');
}
[$result, $writes, $logs] = sheetRun();
sheetExpect($result['result'] === 'success' && $writes === [['go_campaigns', ['google_sheet_ids' => "a'b\\c"], ['campaign_id' => 'OWN'], 1]], 'Expected parameterized unchanged values');
sheetExpect(count($logs) === 1 && $logs[0][2] === 'alice' && $logs[0][3] === '192.0.2.1' && $logs[0][5] === 'SALES', 'Audit identity must be trusted');
foreach ([['ok' => false], ['affected' => 0, 'disappear' => true]] as $db) {
    [$result, $writes, $logs] = sheetRun(['db' => $db]);
    sheetExpect($result['result'] !== 'success' && count($writes) === 1 && !$logs, 'Failed or unmatched write must not succeed or log');
}
[$result] = sheetRun(['db' => ['affected' => 0], 'request' => ['campaign_id' => 'OWN', 'google_sheet_ids' => 'old']]);
sheetExpect($result['result'] === 'success', 'Unchanged update must succeed');
$hash = password_hash('secret', PASSWORD_BCRYPT);
foreach (['secret', $hash] as $pass) {
    [$result] = sheetRun(['hashed' => 1, 'pass' => $pass, 'account' => ['pass_hash' => $hash]]);
    sheetExpect($result['result'] === 'success', 'Valid hashed authentication rejected');
}
[$result] = sheetRun(['account' => ['user_group' => 'ADMIN']]);
sheetExpect($result['result'] === 'success', 'ADMIN campaign policy rejected');
[$result, $writes] = sheetRun(['account' => ['user_group' => 'ADMIN'], 'db' => ['tenants' => ['ADMIN']], 'request' => ['campaign_id' => 'OWN', 'google_sheet_ids' => 'x', 'log_group' => 'ADMIN']]);
sheetExpect($result['result'] !== 'success' && !$writes, 'Tenant ADMIN must not access another group');
[$result] = sheetRun(['account' => ['user_group' => 'ADMIN'], 'db' => ['tenants' => ['ADMIN']], 'ast' => ['campaigns' => ['OWN' => 'ADMIN']]]);
sheetExpect($result['result'] === 'success', 'Tenant ADMIN must be able to access its own campaign');
echo "Issue #10058 campaign Google Sheet tests passed\n";
