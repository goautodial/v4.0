<?php
// Run with: php tests/goMonitorCallTest.php

class MonitorTestDB
{
    public $tables;
    public $writes = [];
    public $rawCalls = [];
    private $conditions = [];
    private $count = 0;

    public function __construct()
    {
        $this->tables = [
            'vicidial_session_data' => [
                ['user' => 'alice', 'session_name' => 'alice-session', 'server_ip' => '10.0.0.1', 'conf_exten' => '1234'],
                ['user' => 'bob', 'session_name' => 'bob-session', 'server_ip' => '10.0.0.1', 'conf_exten' => '5678'],
            ],
            'vicidial_live_agents' => [
                ['user' => 'alice', 'server_ip' => '10.0.0.1', 'conf_exten' => '1234', 'channel' => 'SIP/alice-001', 'call_server_ip' => '10.0.0.1', 'comments' => 'OUTBOUND', 'external_recording' => 42],
                ['user' => 'bob', 'server_ip' => '10.0.0.1', 'conf_exten' => '5678', 'channel' => 'SIP/bob-001', 'call_server_ip' => '10.0.0.1', 'comments' => 'OUTBOUND', 'external_recording' => 43],
            ],
            'recording_log' => [
                ['recording_id' => 42, 'user' => 'alice', 'server_ip' => '10.0.0.1', 'channel' => 'Local/51234@recording', 'filename' => 'recording_123', 'start_epoch' => 1000],
                ['recording_id' => 43, 'user' => 'bob', 'server_ip' => '10.0.0.1', 'channel' => 'Local/55678@recording', 'filename' => 'recording_bob', 'start_epoch' => 1000],
            ],
        ];
    }

    public function escape($value) { return $value; }
    public function where($key, $value, $operator = '=') { $this->conditions[] = [$key, $value, $operator]; }
    public function orderBy($key, $direction) {}
    public function get($table, $limit = null, $columns = null)
    {
        $conditions = $this->conditions;
        $this->conditions = [];
        $rows = array_values(array_filter($this->tables[$table] ?? [], function ($row) use ($conditions) {
            foreach ($conditions as $condition) {
                if ($condition[2] !== '=' || !array_key_exists($condition[0], $row) || (string) $row[$condition[0]] !== (string) $condition[1]) {
                    return false;
                }
            }
            return true;
        }));
        if ($limit !== null) { $rows = array_slice($rows, 0, $limit); }
        $this->count = count($rows);
        return $rows;
    }
    public function getOne($table, $columns = null) { $rows = $this->get($table, 1, $columns); return $rows[0] ?? null; }
    public function getRowCount() { return $this->count; }
    public function getInsertId() { return 99; }
    public function insert($table, $data) { $this->writes[] = ['insert', $table, $data, $this->conditions]; $this->conditions = []; $this->count = 1; return 99; }
    public function update($table, $data)
    {
        $conditions = $this->conditions;
        $this->writes[] = ['update', $table, $data, $conditions];
        $this->conditions = [];
        $this->count = 0;
        foreach ($this->tables[$table] as &$row) {
            foreach ($conditions as $condition) {
                if ($condition[2] !== '=' || !array_key_exists($condition[0], $row) || (string) $row[$condition[0]] !== (string) $condition[1]) {
                    continue 2;
                }
            }
            $row = array_merge($row, $data);
            $this->count++;
        }
        unset($row);
        return true;
    }
    public function rawQuery($sql, $params)
    {
        $this->rawCalls[] = [$sql, $params];
        $this->count = 1;
        return [['channel' => 'Local/51234@recording-abc;1']];
    }
}

function check_agent_login($db, $user) { return $GLOBALS['monitor_logged_in']; }
function get_settings($type, $db, ...$args)
{
    if ($type === 'user') { return (object) ['user' => $GLOBALS['monitor_agent_user'], 'phone_login' => 'phone', 'phone_pass' => 'pass']; }
    if ($type === 'phone') { return (object) ['server_ip' => '10.0.0.1', 'ext_context' => 'recording', 'recording_exten' => '8309']; }
    return (object) [];
}
function expect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
function runMonitor($params, $setup = null)
{
    $astDB = new MonitorTestDB();
    $GLOBALS['monitor_logged_in'] = true;
    $GLOBALS['monitor_agent_user'] = 'alice';
    if ($setup) { $setup($astDB); }
    $goUser = 'alice';
    $campaign = 'campaign';
    $NOW_TIME = '2024-01-01 00:00:00';
    $StarTtimE = 1060;
    $_GET = array_merge([
        'goSessionName' => 'alice-session', 'goTask' => 'MonitorConf', 'goServerIP' => '10.0.0.1',
        'goChannel' => 'Local/51234@recording', 'goFilename' => 'recording_123', 'goExten' => '8309',
        'goExtContext' => 'recording', 'goLeadID' => '123', 'goUniqueID' => 'unique123456', 'goFromVDC' => 'YES',
    ], $params);
    $_POST = [];
    include __DIR__ . '/../goAPIv2/goAgent/goMonitorCall.php';
    return [$APIResult, $astDB];
}
function writesFor($db, $operation, $table)
{
    return array_values(array_filter($db->writes, function ($write) use ($operation, $table) { return $write[0] === $operation && $write[1] === $table; }));
}

$tests = [];
$tests['conference start queues originate and records ownership'] = function () {
    list($result, $db) = runMonitor([]);
    expect($result['result'] === 'success' && $result['recording_id'] === 99, 'start should succeed');
    $manager = writesFor($db, 'insert', 'vicidial_manager');
    $recordings = writesFor($db, 'insert', 'recording_log');
    $agents = writesFor($db, 'update', 'vicidial_live_agents');
    expect(count($manager) === 1 && $manager[0][2]['action'] === 'Originate' && $manager[0][2]['cmd_line_b'] === 'Channel: Local/51234@recording', 'expected conference originate');
    expect(count($recordings) === 1 && $recordings[0][2]['user'] === 'alice' && $recordings[0][2]['filename'] === 'recording_123', 'expected owned recording');
    expect(count($agents) === 1 && $agents[0][2]['external_recording'] === 99 && $agents[0][3] === [['user', 'alice', '='], ['server_ip', '10.0.0.1', '='], ['conf_exten', '1234', '=']] && $db->tables['vicidial_live_agents'][0]['external_recording'] === 99, 'expected scoped agent update');
};
$tests['conference stop updates owned recording and queues hangup'] = function () {
    list($result, $db) = runMonitor(['goTask' => 'StopMonitorConf', 'goExten' => '1234']);
    expect($result['result'] === 'success' && $result['recording_id'] === 42, 'stop should succeed');
    $recordings = writesFor($db, 'update', 'recording_log');
    $agents = writesFor($db, 'update', 'vicidial_live_agents');
    $manager = writesFor($db, 'insert', 'vicidial_manager');
    expect(count($recordings) === 1 && $recordings[0][3] === [['recording_id', 42, '=']] && $recordings[0][2]['length_in_sec'] === 60, 'expected update by owned recording id');
    expect(count($agents) === 1 && $agents[0][2]['external_recording'] === '' && $agents[0][3] === [['user', 'alice', '='], ['server_ip', '10.0.0.1', '='], ['conf_exten', '1234', '='], ['external_recording', 42, '=']] && $db->tables['vicidial_live_agents'][0]['external_recording'] === '', 'expected matching agent recording cleared');
    expect(count($db->rawCalls) === 1 && $db->rawCalls[0][1] === ['10.0.0.1', strlen('Local/51234@recording') + 1, 'Local/51234@recording-'], 'expected scoped live channel lookup');
    expect(count($manager) === 1 && $manager[0][2]['action'] === 'Hangup' && $manager[0][2]['cmd_line_b'] === 'Channel: Local/51234@recording-abc;1', 'expected recording hangup');
};
$tests['conference stop preserves a newer agent recording'] = function () {
    list($result, $db) = runMonitor(['goTask' => 'StopMonitorConf', 'goExten' => '1234'], function ($db) {
        $db->tables['vicidial_live_agents'][0]['external_recording'] = 99;
    });
    expect($result['result'] === 'success' && $result['recording_id'] === 42, 'old recording stop should succeed');
    $agents = writesFor($db, 'update', 'vicidial_live_agents');
    expect(count($agents) === 1 && $agents[0][3] === [['user', 'alice', '='], ['server_ip', '10.0.0.1', '='], ['conf_exten', '1234', '='], ['external_recording', 42, '=']], 'clear must target the stopped recording');
    expect($db->tables['vicidial_live_agents'][0]['external_recording'] === 99, 'newer recording must remain set');
};
$denials = [
    'not logged in' => [[], function ($db) { $GLOBALS['monitor_logged_in'] = false; }],
    'agent identity mismatch' => [[], function ($db) { $GLOBALS['monitor_agent_user'] = 'bob'; }],
    'another user session' => [['goSessionName' => 'bob-session'], null],
    'another user conference' => [['goChannel' => 'Local/55678@recording'], null],
    'mismatched conference channel stop' => [['goTask' => 'StopMonitorConf', 'goExten' => '1234', 'goChannel' => 'Local/55678@recording'], null],
    'mismatched live agent conference' => [[], function ($db) { $db->tables['vicidial_live_agents'][0]['conf_exten'] = '5678'; }],
    'wrong server' => [['goServerIP' => '10.0.0.2'], null],
    'wrong context' => [['goExtContext' => 'other', 'goChannel' => 'Local/51234@other'], null],
    'wrong start extension' => [['goExten' => '8310'], null],
    'wrong stop extension' => [['goTask' => 'StopMonitorConf', 'goExten' => '5678'], null],
    'another user recording' => [['goTask' => 'StopMonitorConf', 'goExten' => '1234', 'goFilename' => 'recording_bob'], null],
    'missing recording' => [['goTask' => 'StopMonitorConf', 'goExten' => '1234', 'goFilename' => 'missing_file'], null],
    'ambiguous recording' => [['goTask' => 'StopMonitorConf', 'goExten' => '1234'], function ($db) { $db->tables['recording_log'][] = $db->tables['recording_log'][0]; }],
    'another user call channel' => [['goTask' => 'Monitor', 'goChannel' => 'SIP/bob-001'], null],
];
foreach ($denials as $name => $case) {
    $tests[$name] = function () use ($case) {
        list($result, $db) = runMonitor($case[0], $case[1]);
        expect($result['result'] === 'error' && $result['message'] === 'Monitor request not authorized.', 'expected authorization denial');
        expect($db->writes === [] && $db->rawCalls === [], 'denial must not write or query hangup targets');
    };
}

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
