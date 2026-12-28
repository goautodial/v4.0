<?php
// Run with: php tests/GoOriginateHardeningTest.php

function originateExpect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

class OriginateTestDB
{
    public $inserts = [];
    public $queueResult = 1;
    public $loggedIn = true;
    private $conditions = [];

    public function where($key, $value) { $this->conditions[$key] = $value; }
    public function get($table, $limit = null, $columns = null)
    {
        $rows = [
            'vicidial_session_data' => ['user' => 'alice', 'session_name' => 'session', 'server_ip' => '192.0.2.1', 'conf_exten' => '1234'],
            'vicidial_live_agents' => ['user' => 'alice', 'server_ip' => '192.0.2.1', 'conf_exten' => '1234', 'campaign_id' => 'CAMP'],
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
    public function escape($value) { return $value; }
    public function insert($table, $data)
    {
        $this->inserts[] = [$table, $data];
        return $table === 'vicidial_manager' ? $this->queueResult : 1;
    }
}

function check_agent_login($db, $user) { return $db->loggedIn; }
function get_settings($type, $db, ...$args)
{
    if ($type === 'user') { return (object) ['user' => 'alice', 'phone_login' => '100', 'phone_pass' => 'secret']; }
    return (object) [];
}

function runOriginate($changes = [], $options = [])
{
    $astDB = new OriginateTestDB();
    $astDB->queueResult = $options['queueResult'] ?? 1;
    $astDB->loggedIn = $options['loggedIn'] ?? true;
    $goUser = 'alice';
    $campaign = 'CAMP';
    $NOW_TIME = '2026-01-01 12:00:00';
    $agentDispatcherAuthorized = $options['agentDispatcherAuthorized'] ?? true;
    $auth = $options['auth'] ?? 1;
    $allowedAPIAccess = $options['allowedAPIAccess'] ?? 1;
    $APIResult = null;
    $_GET = [];
    $_POST = array_merge([
        'goSessionName' => 'session', 'goServerIP' => '192.0.2.1', 'goCampaign' => 'CAMP',
        'goChannel' => 'SIP/100', 'goQueryCID' => '1234567890',
        'goOutboundCID' => '15551234567', 'goExten' => '15557654321',
        'goExtContext' => 'default', 'goExtPriority' => '1',
        'goUseGroupAlias' => '0', 'goPresetName' => '', 'goAccount' => '',
        'goAgentDialedNumber' => '15557654321', 'goAgentDialedType' => 'MANUAL',
        'goLeadID' => '42', 'goStage' => '0', 'goAlertCID' => '0',
        'goCallVariables' => 'foo=bar',
    ], $changes);
    include __DIR__ . '/../goAPIv2/goAgent/goOriginate.php';
    return [$APIResult, $astDB];
}

$tests = [];
foreach ([['agentDispatcherAuthorized' => false], ['auth' => 0], ['allowedAPIAccess' => 0], ['loggedIn' => false]] as $options) {
    $tests['unauthorized ' . key($options)] = function () use ($options) {
        [$result, $db] = runOriginate([], $options);
        originateExpect(($result['result'] ?? null) === 'error', 'Unauthorized request must fail');
        originateExpect($db->inserts === [], 'Unauthorized request must not write to any table');
    };
}

foreach (['goServerIP', 'goChannel', 'goQueryCID', 'goOutboundCID', 'goExten', 'goExtContext', 'goExtPriority', 'goCallVariables', 'goAccount'] as $field) {
    foreach (["\r", "\n", "\r\n", "\0"] as $control) {
        $tests['reject control ' . bin2hex($control) . ' in ' . $field] = function () use ($field, $control) {
            $changes = [$field => 'valid' . $control . 'Action: Logoff'];
            if ($field === 'goAccount') { $changes['goUseGroupAlias'] = '1'; }
            [$result, $db] = runOriginate($changes);
            originateExpect(($result['result'] ?? null) === 'error', 'Control character must be rejected');
            originateExpect($db->inserts === [], 'Rejected input must not write to any table');
        };
    }
}

$tests['queue failure stops logging and reports error'] = function () {
    [$result, $db] = runOriginate([], ['queueResult' => false]);
    originateExpect(($result['result'] ?? null) === 'error', 'Failed manager insert must not report success');
    originateExpect(count($db->inserts) === 1 && $db->inserts[0][0] === 'vicidial_manager', 'Queue failure must stop subsequent writes');
};

$tests['valid request queues and logs originate'] = function () {
    [$result, $db] = runOriginate();
    originateExpect(($result['result'] ?? null) === 'success', 'Valid originate must succeed');
    originateExpect(array_column($db->inserts, 0) === ['vicidial_manager', 'vicidial_dial_log', 'user_call_log'], 'Expected queue and call logs');
    $queue = $db->inserts[0][1];
    foreach (['action' => 'Originate', 'server_ip' => '192.0.2.1', 'callerid' => '1234567890',
        'cmd_line_b' => 'Channel: SIP/100', 'cmd_line_c' => 'Context: default',
        'cmd_line_d' => 'Exten: 15557654321', 'cmd_line_e' => 'Priority: 1',
        'cmd_line_f' => 'Callerid: "1234567890" <15551234567>', 'cmd_line_g' => 'Variable: foo=bar'] as $key => $value) {
        originateExpect(($queue[$key] ?? null) === $value, 'Unexpected queued ' . $key);
    }
};

ob_start();
$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
