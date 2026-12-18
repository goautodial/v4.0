<?php
// Run with: php tests/GoLoadLeadsDeleteListSecurityTest.php
function deleteExpect($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
function error_handle($code) { return 'Error ' . $code; }
function log_action(...$args) { $GLOBALS['deleteLogs'][] = $args; }
class DeleteListTestDB {
    public $account = ['user' => 'api', 'user_level' => 9, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $lists = ['123' => 'SALES', '456' => 'OTHER'];
    public $conditions = [];
    public $writes = [];
    public function where($column, $value) { $this->conditions[$column] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $conditions = $this->conditions; $this->conditions = [];
        if ($table === 'vicidial_users') {
            return $this->account && $conditions['user'] === $this->account['user'] ? $this->account : null;
        }
        if ($table === 'vicidial_lists') {
            $id = $conditions['list_id'];
            return isset($this->lists[$id]) && ($conditions['user_group'] ?? null) === $this->lists[$id] ? ['list_id' => $id] : null;
        }
        throw new RuntimeException('Unexpected table');
    }
    public function delete($table, $limit = null) {
        $this->writes[] = [$table, $this->conditions, $limit]; $this->conditions = [];
        return true;
    }
    public function getLastQuery() { return 'DELETE'; }
}
function runDeleteList($db, $ids, $password = 'secret', $checked = 1, $settings = ['pass_hash_enabled' => 0]) {
    $astDB = $db; $goDB = null; $goUser = 'api'; $goPass = $password;
    $check_result = $checked; $system_settings = $settings; $log_user = 'spoofed'; $log_group = 'OTHER'; $log_ip = '';
    $_REQUEST = ['list_id' => $ids, 'log_user' => 'spoofed'];
    $GLOBALS['deleteLogs'] = [];
    include __DIR__ . '/../goAPIv2/goLoadLeads/goDeleteList.php';
    return $apiresults;
}
$endpoint = __DIR__ . '/../goAPIv2/goLoadLeads/goDeleteList.php';
$output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($endpoint));
deleteExpect($output === 'Direct access denied', 'Direct access was not blocked');
foreach ([['', 1], ['wrong', 1], ['secret', 0]] as [$password, $checked]) {
    $db = new DeleteListTestDB();
    deleteExpect((runDeleteList($db, ['123'], $password, $checked)['code'] ?? '') === '10001' && !$db->writes, 'Invalid credential accepted');
}
foreach (['missing', 'low', 'group'] as $case) {
    $db = new DeleteListTestDB();
    if ($case === 'missing') { $db->account = null; }
    if ($case === 'low') { $db->account['user_level'] = 7; }
    if ($case === 'group') { $db->account['user_group'] = ''; }
    deleteExpect((runDeleteList($db, ['123'])['code'] ?? '') === '10001' && !$db->writes, $case . ' account accepted');
}
foreach ([['456'], ['123', '456'], ['123', '1 OR 1=1'], [['123']], '123', []] as $ids) {
    $db = new DeleteListTestDB();
    deleteExpect(runDeleteList($db, $ids)['result'] !== 'success' && !$db->writes, 'Invalid or foreign batch accepted');
}
$db = new DeleteListTestDB();
$result = runDeleteList($db, ['123', '123']);
deleteExpect($result['result'] === 'success' && count($db->writes) === 3, 'Valid batch failed');
deleteExpect($db->writes[0][1] === ['list_id' => '123', 'user_group' => 'SALES'], 'Delete was not group scoped');
deleteExpect($GLOBALS['deleteLogs'][0][2] === 'api' && $GLOBALS['deleteLogs'][0][5] === 'SALES', 'Log identity was spoofed');
$db = new DeleteListTestDB();
$db->account['pass_hash'] = password_hash('secret', PASSWORD_BCRYPT);
deleteExpect(runDeleteList($db, ['123'], 'secret', 1, ['pass_hash_enabled' => 1])['result'] === 'success', 'Bcrypt password rejected');
deleteExpect(runDeleteList($db, ['123'], $db->account['pass_hash'], 1, ['pass_hash_enabled' => 1])['result'] === 'success', 'Existing hash credential rejected');
echo "GoLoadLeads delete list security tests passed\n";
