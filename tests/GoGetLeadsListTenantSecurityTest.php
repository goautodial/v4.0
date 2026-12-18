<?php
// Run with: php tests/GoGetLeadsListTenantSecurityTest.php
function allowed_campaigns($group, $goDB, $astDB) { $GLOBALS['campaignGroup'] = $group; return ['C1']; }
function error_handle($code) { return 'Error ' . $code; }
function expectListSecurity($condition, $message) { if (!$condition) throw new RuntimeException($message); }
class ListTenantDB {
    public $account = ['user' => 'api', 'user_level' => 8, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $conditions = [], $query = '', $listConditions = [], $reads = [];
    public $count = 0;
    public function escape($value) { return addslashes($value); }
    public function where($column, $value, $operator = '=') { $this->conditions[$column] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $c = $this->conditions; $this->conditions = []; $this->reads[] = $table;
        if ($table === 'vicidial_users') return $c['user'] === $this->account['user'] ? $this->account : null;
        if ($table === 'vicidial_user_groups') return ['allowed_campaigns' => 'C1'];
        throw new RuntimeException('Unexpected table ' . $table);
    }
    public function get($table, $limit = null, $columns = null) {
        $c = $this->conditions; $this->conditions = []; $this->reads[] = $table;
        if ($table === 'vicidial_campaigns') return [['campaign_id' => 'C1']];
        if ($table === 'vicidial_lists') {
            $this->listConditions = $c;
            $rows = ($c['user_group'] ?? '') === 'SALES' ? [['list_id' => '123']] : [];
            $this->count = count($rows); return $rows;
        }
        if ($table === 'go_customers') return [];
        throw new RuntimeException('Unexpected table ' . $table);
    }
    public function getLastQuery() { return ''; }
    public function rawQuery($query) { $this->query = $query; return []; }
}
function runListFixture($request = [], $options = []) {
    $astDB = new ListTenantDB(); $goDB = new ListTenantDB();
    if (isset($options['account'])) $astDB->account = array_merge($astDB->account, $options['account']);
    $goUser = $options['user'] ?? 'api'; $goPass = $options['pass'] ?? 'secret';
    $check_result = $options['checked'] ?? 1; $system_settings = $options['settings'] ?? ['pass_hash_enabled' => 0];
    $log_user = 'spoof'; $log_group = 'OTHER'; $_REQUEST = $request; $apiresults = null;
    include __DIR__ . '/../goAPIv2/goGetLeads/goGetLeads.php';
    return [$apiresults, $astDB, $log_group];
}
foreach ([['pass' => 'wrong'], ['checked' => 0], ['settings' => []], ['account' => ['user_level' => 7]], ['account' => ['user_group' => '']]] as $options) {
    [$result, $db] = runListFixture([], $options);
    expectListSecurity(($result['code'] ?? '') === '10001' && $db->query === '', 'Invalid identity reached list query');
}
[$result, $db, $group] = runListFixture(['list_filter' => '456', 'address_filter' => 'Main']);
expectListSecurity(($result['result'] ?? '') === 'success' && $group === 'SALES' && $GLOBALS['campaignGroup'] === 'SALES', 'Trusted identity not used');
expectListSecurity(($db->listConditions['user_group'] ?? '') === 'SALES', 'Lists not scoped to account group');
expectListSecurity(strpos($db->query, "list_id IN (123) AND list_id = '456'") !== false, 'Requested filter bypassed authorization');
expectListSecurity(strpos($db->query, "vi.list_id IN (123) AND vl.list_id IN (123) AND vl.list_id = '456'") !== false, 'Historical/current list authorization missing');
expectListSecurity(strpos($db->query, "vi.address1 LIKE '%Main%'") !== false, 'Historical address filter not qualified');
expectListSecurity(strpos($db->query, '998') === false && strpos($db->query, '999') === false, 'Special lists granted implicitly');
[$result, $db] = runListFixture([], ['account' => ['user_group' => 'OTHER']]);
expectListSecurity(strpos($db->query, 'list_id IN (-1)') !== false, 'Empty ownership did not fail closed');
$hash = password_hash('secret', PASSWORD_BCRYPT);
foreach (['secret', $hash] as $pass) {
    [$result] = runListFixture([], ['pass' => $pass, 'settings' => ['pass_hash_enabled' => 1], 'account' => ['pass_hash' => $hash]]);
    expectListSecurity(($result['result'] ?? '') === 'success', 'Valid bcrypt credential rejected');
}
[$result, $db] = runListFixture([], ['account' => ['user_level' => 9, 'user_group' => 'ADMIN']]);
expectListSecurity(($db->listConditions['user_group'] ?? '') === 'ADMIN', 'Admin bypassed ownership policy');
$path = __DIR__ . '/../goAPIv2/goGetLeads/goGetLeads.php';
expectListSecurity(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)) === 'Direct access denied', 'Direct access accepted');
echo "List tenant security tests passed\n";
