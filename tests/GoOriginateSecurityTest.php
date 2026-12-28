<?php
// Run with: php tests/GoOriginateSecurityTest.php

function expectOriginate($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
function check_agent_login($db, $user) { return $db->loggedIn; }
function get_settings($type, $db, ...$args) {
    return (object) ['user' => 'alice', 'phone_login' => '100', 'phone_pass' => 'secret'];
}
class OriginateTestDB {
    public $writes = [];
    public $queueResult = 1;
    public $loggedIn = true;
    private $conditions = [];
    public function where($key, $value) { $this->conditions[$key] = $value; }
    public function get($table, $limit = null, $columns = null) {
        $rows = [
            'vicidial_session_data' => ['user' => 'alice', 'session_name' => 'session', 'server_ip' => '127.0.0.1', 'conf_exten' => '1234'],
            'vicidial_live_agents' => ['user' => 'alice', 'server_ip' => '127.0.0.1', 'conf_exten' => '1234', 'campaign_id' => 'TEST'],
        ];
        if (!isset($rows[$table])) { throw new RuntimeException('Unexpected query: ' . $table); }
        $row = $rows[$table];
        $conditions = $this->conditions;
        $this->conditions = [];
        foreach ($conditions as $key => $value) {
            if (!isset($row[$key]) || $row[$key] !== $value) { return []; }
        }
        return [$row];
    }
    public function escape($value) { return addslashes($value); }
    public function insert($table, $data) {
        $this->writes[] = [$table, $data];
        return $table === 'vicidial_manager' ? $this->queueResult : 1;
    }
}
function runOriginate($get, $post = [], $authorized = true, $access = true, $queueResult = 1, $loggedIn = true, $dispatcher = true) {
    $_GET = $get;
    $_POST = $post;
    $goUser = 'alice';
    $auth = $authorized ? 1 : 0;
    $allowedAPIAccess = $access;
    $agentDispatcherAuthorized = $dispatcher;
    $NOW_TIME = '2026-01-01 00:00:00';
    $campaign = 'TEST';
    $astDB = new OriginateTestDB();
    $astDB->queueResult = $queueResult;
    $astDB->loggedIn = $loggedIn;
    $APIResult = null;
    include __DIR__ . '/../goAPIv2/goAgent/goOriginate.php';
    return [$APIResult, $astDB->writes];
}
$valid = [
    'goSessionName' => 'session', 'goCampaign' => 'TEST',
    'goServerIP' => '127.0.0.1', 'goChannel' => 'Local/123@context/n',
    'goQueryCID' => 'CID123456789', 'goOutboundCID' => '+123456789',
    'goExten' => '123#', 'goExtContext' => 'default', 'goExtPriority' => '1',
    'goAccount' => 'alias', 'goCallVariables' => 'foo=bar|baz=qux',
    'goUseGroupAlias' => '0', 'goLeadID' => '0', 'goStage' => '0',
    'goAlertCID' => '0', 'goPresetName' => '',
];
foreach (['GET', 'POST'] as $method) {
    foreach (['goServerIP', 'goChannel', 'goQueryCID', 'goOutboundCID', 'goExten', 'goExtContext', 'goExtPriority', 'goAccount', 'goCallVariables'] as $field) {
        foreach (["\r", "\n", "\0", "\x1f", "\x7f"] as $control) {
            $input = $valid;
            $input[$field] .= $control . 'Injected: yes';
            [$result, $writes] = runOriginate($method === 'GET' ? $input : [], $method === 'POST' ? $input : []);
            expectOriginate($result['result'] === 'error' && !$writes, "$method $field control character must be rejected");
        }
        $input = $valid;
        $input[$field] = ['bad'];
        [$result, $writes] = runOriginate($method === 'GET' ? $input : [], $method === 'POST' ? $input : []);
        expectOriginate($result['result'] === 'error' && !$writes, "$method $field array must be rejected");
    }
}
foreach ([[false, true, true], [true, false, true], [true, true, false]] as [$auth, $access, $dispatcher]) {
    [$result, $writes] = runOriginate($valid, [], $auth, $access, 1, true, $dispatcher);
    expectOriginate($result['result'] === 'error' && !$writes, 'Unauthorized request must not write');
}
[$result, $writes] = runOriginate($valid, [], true, true, 1, false);
expectOriginate($result['result'] === 'error' && !$writes, 'Logged-out agent must not write');
[$result, $writes] = runOriginate($valid, [], true, true, false);
expectOriginate($result['result'] === 'error' && count($writes) === 1, 'Queue failure must not report success or write logs');
[$result, $writes] = runOriginate($valid);
expectOriginate($result['result'] === 'success' && count($writes) === 2, 'Valid request must queue and log');
expectOriginate($writes[0][1]['cmd_line_b'] === 'Channel: Local/123@context/n', 'Channel must be preserved');
expectOriginate($writes[0][1]['cmd_line_g'] === 'Variable: foo=bar|baz=qux', 'Call variables must be preserved');
echo "GoOriginate security tests passed\n";
