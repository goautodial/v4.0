<?php
// Run with: php tests/GoUpdateDispoIssue10079Test.php

function dispoExpect($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
function check_agent_login($db, $user) { return true; }
function get_settings($type, $db, ...$args) {
    return $type === 'user' ? (object) ['user' => 'alice', 'phone_login' => 'p', 'phone_pass' => 'p'] : (object) [];
}

class DispoTestDB {
    public $rows;
    public $writes = [];
    public $conditions = [];
    private $count = 0;
    public function __construct($rows) { $this->rows = $rows; }
    public function escape($v) { return $v; }
    public function where($key, $value, $op = '=') { $this->conditions[] = [$key, $value, $op]; }
    public function orderBy($key, $direction) {}
    public function getOne($table, $columns = null) {
        $conditions = $this->conditions;
        $this->conditions = [];
        $rows = array_values(array_filter($this->rows, function ($row) use ($conditions) {
            foreach ($conditions as [$key, $value, $op]) {
                if (!array_key_exists($key, $row) || ($op === '=' && (string) $row[$key] !== (string) $value) || ($op === '<=' && (int) $row[$key] > (int) $value)) { return false; }
            }
            return true;
        }));
        usort($rows, function ($a, $b) { return $b['agent_log_id'] <=> $a['agent_log_id']; });
        $this->count = count($rows) ? 1 : 0;
        return $rows[0] ?? null;
    }
    public function getRowCount() { return $this->count; }
    public function update($table, $data, $limit = null) { $this->writes[] = [$table, $data, $this->conditions]; $this->conditions = []; return true; }
    public function rawQuery($sql, $params = []) { return [['Field' => 'ring_callerid']]; }
}

$path = __DIR__ . '/../goAPIv2/goAgent/goUpdateDispo.php';
$source = file_get_contents($path);
function dispoSection($source, $start, $end) {
    $a = strpos($source, $start);
    $b = $a === false ? false : strpos($source, $end, $a);
    dispoExpect($a !== false && $b !== false, 'Handler section not found');
    return substr($source, $a, $b - $a);
}
function dispoRow($id, $user, $lead) {
    return ['agent_log_id' => $id, 'user' => $user, 'lead_id' => $lead, 'uniqueid' => 'call-1', 'talk_epoch' => 2000, 'wait_epoch' => 1900, 'dispo_epoch' => 2100, 'dispo_sec' => 0, 'comments' => ''];
}
function deniedDispo($rows, $id, $lead = '10') {
    global $path;
    $astDB = new DispoTestDB($rows);
    $goUser = 'alice';
    $_GET = ['goDispoChoice' => 'SALE', 'goLeadID' => $lead, 'goAgentLogID' => $id];
    $_POST = [];
    include $path;
    return [$APIResult, $astDB];
}

foreach ([
    'foreign log' => [[dispoRow(10, 'bob', '10')], '10'],
    'wrong lead' => [[dispoRow(10, 'alice', '11')], '10'],
    'missing log' => [[], '10'],
    'missing id' => [[dispoRow(10, 'alice', '10')], ''],
] as $name => [$rows, $id]) {
    [$result, $db] = deniedDispo($rows, $id);
    dispoExpect($result['result'] === 'error' && $db->writes === [], "$name must fail before writes");
}

// Exercise the actual preflight and agent-log update using the same DB double.
function ownedLogTest($source) {
    $astDB = new DispoTestDB([dispoRow(8, 'alice', '10'), dispoRow(9, 'bob', '10'), dispoRow(10, 'alice', '11')]);
    $agent_log_id = '10'; $lead_id = '10'; $goUser = 'alice';
    eval(dispoSection($source, "\t\t\$astDB->where('agent_log_id', \$agent_log_id ?? ''", "\t\tif (!isset(\$recipient))"));
    dispoExpect($agent_log_id === 8, 'Must select latest matching owned log, not a foreign or wrong-lead log');
    $uniqueid = ''; $log_dispo_choice = 'SALE'; $MDnextCID = ''; $dial_method = '';
    eval(dispoSection($source, "\t\t\$dispo_sec = 0;", "\t\t//\$stmt=\"UPDATE vicidial_campaigns"));
    dispoExpect(count($astDB->writes) === 1, 'Expected one agent log update');
    [$table, $data, $conditions] = $astDB->writes[0];
    dispoExpect($table === 'vicidial_agent_log' && $data['status'] === 'SALE' && $data['uniqueid'] === 'call-1', 'Expected existing disposition behavior');
    dispoExpect($conditions === [['agent_log_id', 8, '='], ['lead_id', '10', '='], ['user', 'alice', '=']], 'Update must remain scoped to selected owned log and lead');
}
ownedLogTest($source);

function ringCleanupTest($source, $callerId) {
    $astDB = new DispoTestDB([]); $MDnextCID = $callerId; $goUser = 'alice'; $server_ip = '10.0.0.1';
    eval(dispoSection($source, "\t\t\t\t\$ringCallerIdColumn =", "\t\t\t} else {"));
    return $astDB->writes;
}
$writes = ringCleanupTest($source, 'M123');
dispoExpect(count($writes) === 1 && $writes[0][0] === 'vicidial_live_agents' && $writes[0][2] === [['user', 'alice', '='], ['server_ip', '10.0.0.1', '='], ['ring_callerid', 'M123', '=']], 'Ring cleanup must target only the agent and matching caller ID');
dispoExpect(ringCleanupTest($source, '') === [], 'Empty caller ID must not clear ring state');
echo "Issue #10079 disposition hardening tests passed.\n";
