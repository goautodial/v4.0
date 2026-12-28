<?php
// Run with: php tests/GoOriginateSessionBindingTest.php
class BindingDB {
    public $writes = [];
    public $conditions = [];
    public $tables = [
        'vicidial_session_data' => [['user' => 'alice', 'session_name' => 'session', 'server_ip' => '192.0.2.1', 'conf_exten' => '1234']],
        'vicidial_live_agents' => [['user' => 'alice', 'server_ip' => '192.0.2.1', 'conf_exten' => '1234', 'campaign_id' => 'CAMP']],
        'vicidial_xfer_stats' => [],
    ];
    public function escape($value) { return $value; }
    public function where($key, $value) { $this->conditions[] = [$key, $value]; }
    public function get($table, $limit = null, $columns = null) {
        $conditions = $this->conditions;
        $this->conditions = [];
        $rows = array_values(array_filter($this->tables[$table], function ($row) use ($conditions) {
            foreach ($conditions as [$key, $value]) {
                if (!isset($row[$key]) || $row[$key] !== $value) return false;
            }
            return true;
        }));
        return $limit === null ? $rows : array_slice($rows, 0, $limit);
    }
    public function getRowCount() { return 0; }
    public function insert($table, $data) { $this->writes[] = [$table, $data]; return 1; }
    public function update($table, $data) { $this->writes[] = [$table, $data]; return true; }
}
function check_agent_login($db, $user) { return $GLOBALS['binding_login']; }
function get_settings($type, $db, ...$args) { return (object) ['user' => $GLOBALS['binding_user']]; }
function bindingRun($changes = [], $setup = null, $method = 'POST') {
    $astDB = new BindingDB();
    $GLOBALS['binding_login'] = true;
    $GLOBALS['binding_user'] = 'alice';
    if ($setup) $setup($astDB);
    $goUser = 'alice'; $auth = 1; $allowedAPIAccess = true; $agentDispatcherAuthorized = true;
    $NOW_TIME = '2026-01-01 00:00:00'; $campaign = 'untrusted';
    $input = array_merge(['goSessionName' => 'session', 'goServerIP' => '192.0.2.1', 'goCampaign' => 'CAMP',
        'goChannel' => 'Local/123@context/n', 'goQueryCID' => 'CID123456789', 'goOutboundCID' => '123456',
        'goExten' => '123#', 'goExtContext' => 'default', 'goExtPriority' => '1', 'goAccount' => '',
        'goCallVariables' => 'foo=bar', 'goUseGroupAlias' => '0', 'goLeadID' => '42', 'goStage' => '0',
        'goAlertCID' => '0', 'goPresetName' => 'sales', 'goAgentDialedNumber' => '123', 'goAgentDialedType' => 'MANUAL'], $changes);
    $_GET = $method === 'GET' ? $input : []; $_POST = $method === 'POST' ? $input : [];
    include __DIR__ . '/../goAPIv2/goAgent/goOriginate.php';
    return [$APIResult, $astDB->writes];
}
function bindingAssert($condition, $message) { if (!$condition) throw new RuntimeException($message); }
foreach (['GET', 'POST'] as $method) {
    [$result, $writes] = bindingRun([], null, $method);
    bindingAssert($result['result'] === 'success', "$method valid request failed");
    bindingAssert(array_column($writes, 0) === ['vicidial_manager', 'vicidial_dial_log', 'user_call_log', 'vicidial_xfer_stats'], 'Expected queue and logs');
    bindingAssert($writes[0][1]['server_ip'] === '192.0.2.1' && $writes[0][1]['cmd_line_b'] === 'Channel: Local/123@context/n', 'Queue changed');
    bindingAssert($writes[2][1]['campaign_id'] === 'CAMP' && $writes[3][1]['campaign_id'] === 'CAMP', 'Campaign must come from live agent');
}
$cases = [
    'logged out' => [[], function ($db) { $GLOBALS['binding_login'] = false; }],
    'identity mismatch' => [[], function ($db) { $GLOBALS['binding_user'] = 'bob'; }],
    'missing session' => [['goSessionName' => ''], null],
    'invalid session type' => [['goSessionName' => []], null],
    'other session' => [['goSessionName' => 'other'], null],
    'server spoof' => [['goServerIP' => '192.0.2.2'], null],
    'campaign spoof' => [['goCampaign' => 'OTHER'], null],
    'missing campaign' => [['goCampaign' => ''], null],
    'duplicate session' => [[], function ($db) { $db->tables['vicidial_session_data'][] = $db->tables['vicidial_session_data'][0]; }],
    'missing live agent' => [[], function ($db) { $db->tables['vicidial_live_agents'] = []; }],
    'duplicate live agent' => [[], function ($db) { $db->tables['vicidial_live_agents'][] = $db->tables['vicidial_live_agents'][0]; }],
    'live conference mismatch' => [[], function ($db) { $db->tables['vicidial_live_agents'][0]['conf_exten'] = '9999'; }],
    'live server mismatch' => [[], function ($db) { $db->tables['vicidial_live_agents'][0]['server_ip'] = '192.0.2.2'; }],
    'live user mismatch' => [[], function ($db) { $db->tables['vicidial_live_agents'][0]['user'] = 'bob'; }],
    'session user mismatch' => [[], function ($db) { $db->tables['vicidial_session_data'][0]['user'] = 'bob'; }],
];
foreach ($cases as $name => [$changes, $setup]) {
    [$result, $writes] = bindingRun($changes, $setup);
    bindingAssert($result['result'] === 'error' && $writes === [], "$name must deny without writes");
}
echo "Originate session binding tests passed\n";
