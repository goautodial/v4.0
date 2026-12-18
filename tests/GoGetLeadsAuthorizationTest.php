<?php
// Run with: php tests/GoGetLeadsAuthorizationTest.php
require_once __DIR__ . '/../goAPIv2/goGetLeads/leadAuthorization.php';
function expectLead($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function error_handle($code) { return 'Error ' . $code; }
class LeadAuthDB {
    public $account = ['user' => 'api', 'user_level' => 8, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $conditions = [];
    public $reads = [];
    public function where($column, $value, $op = '=') { $this->conditions[$column] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $c = $this->conditions; $this->conditions = []; $this->reads[] = $table;
        if ($table === 'vicidial_users') return ($c['user'] === ($this->account['user'] ?? null)) ? $this->account : null;
        if ($table === 'vicidial_list') return ($c['lead_id'] === '10') ? ['lead_id' => '10', 'list_id' => '123'] : null;
        if ($table === 'vicidial_lists') return ($c['list_id'] === '123' && $c['user_group'] === 'SALES') ? ['list_id' => '123'] : null;
        throw new RuntimeException('Unexpected read: ' . $table);
    }
}
function authLead($db, $user = 'api', $pass = 'secret', $checked = 1, $settings = ['pass_hash_enabled' => 0], $id = '10') {
    return authorizeLeadResource($db, $user, $pass, $checked, $settings, $id);
}
$db = new LeadAuthDB();
expectLead(authLead($db)['group'] === 'SALES', 'Valid account rejected');
foreach ([['api', '', 1], ['api', 'wrong', 1], ['api', 'secret', 0], ['', 'secret', 1]] as [$u, $p, $c]) {
    expectLead(!authLead(new LeadAuthDB(), $u, $p, $c), 'Invalid credentials accepted');
}
foreach (['low', 'group', 'foreign'] as $case) {
    $db = new LeadAuthDB();
    if ($case === 'low') $db->account['user_level'] = 7;
    if ($case === 'group') $db->account['user_group'] = '';
    if ($case === 'foreign') $db->account['user_group'] = 'OTHER';
    expectLead(!authLead($db), $case . ' accepted');
}
expectLead(!authLead(new LeadAuthDB(), 'api', 'secret', 1, ['pass_hash_enabled' => 0], '10 OR 1=1'), 'Invalid lead accepted');
$db = new LeadAuthDB(); $db->account['pass_hash'] = password_hash('secret', PASSWORD_BCRYPT);
expectLead((bool) authLead($db, 'api', 'secret', 1, ['pass_hash_enabled' => 1]), 'Bcrypt rejected');
expectLead((bool) authLead($db, 'api', $db->account['pass_hash'], 1, ['pass_hash_enabled' => 1]), 'Hash credential rejected');
foreach (['goEditLeads', 'goDeleteLead', 'goGetLeadsInfo'] as $endpoint) {
    $path = __DIR__ . '/../goAPIv2/goGetLeads/' . $endpoint . '.php';
    expectLead(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)) === 'Direct access denied', $endpoint . ' direct access accepted');
    $astDB = new LeadAuthDB(); $astDB->account['user_group'] = 'OTHER';
    $goUser = 'api'; $goPass = 'secret'; $check_result = 1; $system_settings = ['pass_hash_enabled' => 0];
    $log_user = 'spoofed'; $log_group = 'SALES'; $_REQUEST = ['lead_id' => '10'];
    include $path;
    expectLead(($apiresults['code'] ?? '') === '10001' && $astDB->reads === ['vicidial_users', 'vicidial_list', 'vicidial_lists'], $endpoint . ' allowed foreign lead');
}
$astDB = new LeadAuthDB(); $goUser = 'api'; $goPass = 'secret'; $check_result = 1; $system_settings = ['pass_hash_enabled' => 0];
$_REQUEST = ['lead_id' => '10', 'list_id' => '456'];
include __DIR__ . '/../goAPIv2/goGetLeads/goEditLeads.php';
expectLead(($apiresults['code'] ?? '') === '10001', 'Foreign custom list accepted');
// Exercise endpoint sequencing, including unchanged updates and stale delete counts.
function log_action(...$args) { $GLOBALS['leadEvents'][] = 'log'; }
class LeadWriteDB extends LeadAuthDB {
    public $count = 0;
    public $writeOk = true;
    public $affected = 1;
    public $stillExists = true;
    public $leadReads = 0;
    public function escape($value) { return (string) $value; }
    public function getRowCount() { return $this->count; }
    public function getLastQuery() { return 'DELETE lead'; }
    public function getOne($table, $columns = null) {
        if ($table === 'vicidial_list') {
            $this->leadReads++;
            if ($this->leadReads > 1 && !$this->stillExists) { $this->conditions = []; return null; }
        }
        return parent::getOne($table, $columns);
    }
    public function get($table, $limit = null, $columns = null) {
        $this->conditions = [];
        if ($table === 'vicidial_list') {
            $this->count = 1;
            return [array_fill_keys(['first_name', 'middle_initial', 'last_name', 'gender', 'email', 'phone_number', 'alt_phone', 'address1', 'address2', 'address3', 'city', 'state', 'province', 'postal_code', 'country_code', 'date_of_birth', 'title', 'status'], '')];
        }
        $GLOBALS['leadEvents'][] = 'custom read'; $this->count = 0; return [];
    }
    public function update($table, $data) { $GLOBALS['leadEvents'][] = 'lead update'; $this->conditions = []; $this->count = $this->affected; return $this->writeOk; }
    public function delete($table) { $GLOBALS['leadEvents'][] = 'lead delete'; $this->conditions = []; $this->count = 99; return $this->writeOk; }
    public function rawQuery($query) {
        if ($query === 'SELECT ROW_COUNT() AS affected_rows') return [['affected_rows' => $this->affected]];
        $GLOBALS['leadEvents'][] = 'custom table'; return [['exists' => 1]];
    }
    public function insert($table, $data) { $GLOBALS['leadEvents'][] = 'custom insert'; return true; }
}
class LeadCustomerDB {
    public $count = 1;
    public function where($column, $value) { return $this; }
    public function getOne($table, $columns = null) { $GLOBALS['leadEvents'][] = 'customer read'; return ['lead_id' => '10']; }
    public function delete($table) { $GLOBALS['leadEvents'][] = 'customer delete'; return true; }
    public function getLastQuery() { return 'DELETE customer'; }
}
function runLeadWrite($endpoint, $ok, $affected, $exists = true) {
    $astDB = new LeadWriteDB(); $astDB->writeOk = $ok; $astDB->affected = $affected; $astDB->stillExists = $exists;
    $goDB = new LeadCustomerDB(); $goUser = 'api'; $goPass = 'secret'; $check_result = 1;
    $system_settings = ['pass_hash_enabled' => 0]; $log_ip = ''; $GLOBALS['leadEvents'] = [];
    $_REQUEST = ['lead_id' => '10', 'custom_fields' => ['field' => 'value'], 'is_customer' => '0'];
    include __DIR__ . '/../goAPIv2/goGetLeads/' . $endpoint . '.php';
    return [$apiresults, $GLOBALS['leadEvents']];
}
foreach ([['goEditLeads', false, 0, true], ['goEditLeads', true, 0, false], ['goDeleteLead', false, 0, true], ['goDeleteLead', true, 0, true]] as [$endpoint, $ok, $count, $exists]) {
    [$result, $events] = runLeadWrite($endpoint, $ok, $count, $exists);
    expectLead($result['result'] !== 'success' && count($events) === 1, $endpoint . ' performed side effects after failed or unmatched write');
}
foreach ([0, 1] as $count) {
    [$result, $events] = runLeadWrite('goEditLeads', true, $count);
    expectLead($result['result'] === 'success' && in_array('custom insert', $events, true) && in_array('customer delete', $events, true), 'Matched edit did not complete');
}
[$result, $events] = runLeadWrite('goDeleteLead', true, 1);
expectLead($result['result'] === 'success' && array_search('lead delete', $events, true) < array_search('customer delete', $events, true), 'Delete sequence incorrect');
echo "Lead authorization tests passed\n";
