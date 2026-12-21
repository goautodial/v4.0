<?php
// Run with: php tests/GoGetLeadsOfListSecurityTest.php
function leadsExpect($value, $message) { if (!$value) throw new RuntimeException($message); }
function error_handle($code) { return 'Error ' . $code; }
class LeadsOfListDB {
    public $account = ['user' => 'alice', 'user_level' => 8, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $conditions = [], $queries = [], $join = null;
    public function where($key, $value) { $this->conditions[$key] = $value; }
    public function getOne($table, $columns) {
        $conditions = $this->conditions; $this->conditions = []; $this->queries[] = [$table, $conditions];
        return $table === 'vicidial_users' && ($conditions['user'] ?? '') === ($this->account['user'] ?? null) ? $this->account : null;
    }
    public function join($table, $condition, $type) { $this->join = [$table, $condition, $type]; }
    public function get($table, $limit, $columns) {
        $this->queries[] = [$table, $this->conditions, $columns];
        return $this->conditions === ['leads.list_id' => '123', 'lists.user_group' => 'SALES'] ? [['phone_number' => '555']] : [];
    }
}
function runLeadsAction($db, $request, $options = []) {
    $astDB = $db; $goUser = $options['user'] ?? 'alice'; $goPass = $options['pass'] ?? 'secret';
    $check_result = $options['checked'] ?? 1; $system_settings = $options['settings'] ?? ['pass_hash_enabled' => 0];
    $_REQUEST = $request; $apiresults = null;
    include __DIR__ . '/../goAPIv2/goUploadLeads/goGetLeadsOfList.php';
    return $apiresults;
}
$path = __DIR__ . '/../goAPIv2/goUploadLeads/goGetLeadsOfList.php';
leadsExpect(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)) === 'Direct access denied', 'Direct access accepted');
foreach ([['pass' => 'wrong'], ['pass' => ''], ['checked' => 0], ['settings' => []], ['user' => 'missing']] as $options) {
    $db = new LeadsOfListDB(); $result = runLeadsAction($db, ['goListId' => '123'], $options);
    leadsExpect(($result['code'] ?? '') === '10001' && $db->join === null, 'Invalid principal accepted');
}
foreach ([['user_level' => 7], ['user_group' => ''], ['user' => 'other']] as $override) {
    $db = new LeadsOfListDB(); $db->account = array_merge($db->account, $override);
    leadsExpect((runLeadsAction($db, ['goListId' => '123'])['code'] ?? '') === '10001' && $db->join === null, 'Invalid account accepted');
}
foreach ([[], ['goListId' => ['123']], ['goListId' => '123 OR 1=1']] as $request) {
    $db = new LeadsOfListDB();
    leadsExpect(runLeadsAction($db, $request)['result'] === 'error' && $db->join === null, 'Invalid list accepted');
}
$db = new LeadsOfListDB();
$result = runLeadsAction($db, ['goListId' => '123', 'log_group' => 'OTHER', 'log_user' => 'other']);
leadsExpect($result === ['result' => 'success', 'data' => [['phone_number' => '555']]], 'Authorized list failed');
leadsExpect($db->join === ['vicidial_lists lists', 'lists.list_id = leads.list_id', 'INNER'] && $db->conditions['lists.user_group'] === 'SALES', 'Ownership not enforced in query');
$db = new LeadsOfListDB();
leadsExpect(runLeadsAction($db, ['goListId' => '456'])['data'] === [], 'Foreign list leaked');
$db = new LeadsOfListDB(); $db->account['pass_hash'] = password_hash('secret', PASSWORD_BCRYPT);
foreach (['secret', $db->account['pass_hash']] as $pass) {
    leadsExpect(runLeadsAction($db, ['goListId' => '123'], ['pass' => $pass, 'settings' => ['pass_hash_enabled' => 1]])['result'] === 'success', 'Bcrypt principal rejected');
    $db->conditions = [];
}

echo "GoGetLeadsOfList API security tests passed\n";
