<?php
// Run with: php tests/GoAssignAgentsIssue10049Test.php
// Handler-level tests use in-memory databases; they do not exercise the HTTP dispatcher.

function assignAssert($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
function error_handle($code, ...$args) { return 'error'; }
function go_get_groupid($user, $db) { return $user === 'manager' || $user === 'agentA' ? 'TENANT_A' : 'TENANT_B'; }
function checkIfTenant($group, $db) { return true; }
function log_action(...$args) { $GLOBALS['assignLogs'][] = $args; return 1; }

class AssignAgentsDB {
    public $tables, $writes = [], $conditions = [], $count = 0;
    private $joins = [];
    public function __construct($tables) { $this->tables = $tables; }
    public function escape($value) { return $value; }
    public function where($key, $value, $op = '=') { $this->conditions[] = [$key, $value, strtoupper($op)]; return $this; }
    public function join($table, $condition, $type = '') { $this->joins[] = $table; return $this; }
    public function orderBy(...$args) { return $this; }
    private function matches($row, $conditions) {
        foreach ($conditions as [$key, $value, $op]) {
            $key = substr(strrchr('.' . $key, '.'), 1);
            if (!array_key_exists($key, $row)) { return false; }
            if ($op === 'IN' || $op === 'NOT IN') {
                $in = in_array((string) $row[$key], array_map('strval', (array) $value), true);
                if (($op === 'IN') !== $in) { return false; }
            } elseif ($op === '=' && (string) $row[$key] !== (string) $value) { return false; }
        }
        return true;
    }
    public function get($table, $limit = null, $columns = '*') {
        $conditions = $this->conditions; $this->conditions = []; $this->joins = [];
        $base = explode(' ', $table)[0];
        if (!array_key_exists($base, $this->tables)) { throw new RuntimeException('Unexpected read table: ' . $table); }
        $rows = array_values(array_filter($this->tables[$base], function ($row) use ($conditions) { return $this->matches($row, $conditions); }));
        if ($base === 'vicidial_campaign_agents' && strpos($table, ' ') !== false) {
            foreach ($rows as &$row) {
                foreach ($this->tables['vicidial_users'] as $user) { if ($user['user'] === $row['user']) { $row = array_merge($row, $user); break; } }
                foreach ($this->tables['vicidial_campaigns'] as $campaign) { if ($campaign['campaign_id'] === $row['campaign_id']) { $row = array_merge($row, $campaign); break; } }
                $row['campaign_agent'] = $row['id'] ?? 1;
            }
            unset($row);
        }
        $this->count = count($rows);
        return $rows;
    }
    public function getOne($table, $columns = '*') { $rows = $this->get($table, 1, $columns); return $rows[0] ?? null; }
    public function getValue($table, $column, $limit = null) { $row = $this->getOne($table, $column); return $row[$column] ?? null; }
    public function getRowCount() { return $this->count; }
    public function insert($table, $data) { $this->writes[] = ['insert', $table, $data]; $data['id'] = count($this->tables[$table] ?? []) + 1; $this->tables[$table][] = $data; return $data['id']; }
    public function update($table, $data) {
        $conditions = $this->conditions; $this->conditions = [];
        $this->writes[] = ['update', $table, $data, $conditions]; $this->count = 0;
        foreach ($this->tables[$table] as &$row) { if ($this->matches($row, $conditions)) { $row = array_merge($row, $data); $this->count++; } }
        unset($row); return true;
    }
    public function getLastQuery() { return 'fixture query'; }
    public function getInsertId() { return 1; }
}

function runAssignment($options = []) {
    $users = [
        ['user_id' => 1, 'user' => 'manager', 'full_name' => 'Manager', 'user_group' => 'TENANT_A', 'user_level' => 9, 'pass' => 'secret', 'active' => 'Y'],
        ['user_id' => 2, 'user' => 'agentA', 'full_name' => 'Agent A', 'user_group' => 'TENANT_A', 'user_level' => 1, 'pass' => 'secret', 'active' => 'Y'],
        ['user_id' => 3, 'user' => 'agentB', 'full_name' => 'Agent B', 'user_group' => 'TENANT_B', 'user_level' => 1, 'pass' => 'secret', 'active' => 'Y'],
    ];
    $users[0]['active'] = $options['actor_active'] ?? 'Y';
    $astDB = new AssignAgentsDB(['vicidial_users' => $users, 'vicidial_campaign_agents' => [], 'vicidial_campaigns' => [
        ['campaign_id' => 'CA', 'campaign_name' => 'Campaign A', 'user_group' => 'TENANT_A'],
        ['campaign_id' => 'CB', 'campaign_name' => 'Campaign B', 'user_group' => 'TENANT_B'],
    ], 'system_settings' => [['pass_hash_enabled' => 0]], 'vicidial_user_groups' => [ ['user_group' => 'TENANT_A'], ['user_group' => 'TENANT_B'] ]]);
    $goDB = new AssignAgentsDB(['users' => [
        ['userid' => 1, 'name' => 'manager', 'user_group' => 'TENANT_A', 'location_id' => 10],
        ['userid' => 2, 'name' => 'agentA', 'user_group' => 'TENANT_A', 'location_id' => 10],
        ['userid' => 3, 'name' => 'agentB', 'user_group' => 'TENANT_B', 'location_id' => 20],
    ], 'user_access_group' => [
        ['user_group' => 'TENANT_A', 'permissions' => json_encode(['user' => $options['permissions'] ?? ['user_update' => 'U']])],
    ], 'locations' => [
        ['id' => 11, 'name' => 'Location A', 'user_group' => 'TENANT_A', 'active' => 1],
        ['id' => 21, 'name' => 'Location B', 'user_group' => 'TENANT_B', 'active' => 1],
    ]]);
    $input = array_merge(['agents' => [2], 'campaigns' => ['CA'], 'location' => 'Location A', 'log_user' => 'forged', 'log_group' => 'TENANT_B'], $options['input'] ?? []);
    $_GET = []; $_POST = $input; $_REQUEST = $input;
    $goUser = $options['actor'] ?? 'manager'; $goPass = 'secret';
    $check_result = $options['auth'] ?? 1; $auth = $check_result; $allowedAPIAccess = 1;
    $session_user = $goUser; $log_user = 'forged'; $log_group = 'TENANT_B'; $log_ip = '127.0.0.1';
    $GLOBALS['assignLogs'] = [];
    $before = [$astDB->tables, $goDB->tables];
    include __DIR__ . '/../goAPIv2/goLocations/goAssignAgents.php';
    return [$APIResult ?? $apiresults ?? null, $astDB, $goDB, $GLOBALS['assignLogs'], $before];
}

$cases = [];
foreach ([
    'unauthenticated' => ['auth' => 0],
    'low privilege' => ['actor' => 'agentA'],
    'inactive level 9' => ['actor_active' => 'N'],
    'missing user update permission' => ['permissions' => []],
    'low privilege self assignment' => ['actor' => 'agentA', 'input' => ['agents' => [2]]],
    'permitted actor self assignment' => ['input' => ['agents' => [1]]],
    'foreign agent' => ['input' => ['agents' => [3]]],
    'foreign campaign' => ['input' => ['campaigns' => ['CB']]],
    'foreign location' => ['input' => ['location' => 'Location B']],
    'mixed agents must be atomic' => ['input' => ['agents' => [2, 3]]],
    'mixed campaigns must be atomic' => ['input' => ['campaigns' => ['CA', 'CB']]],
] as $name => $options) {
    $cases[$name] = function () use ($options) {
        [$result, $ast, $go, $logs, $before] = runAssignment($options);
        assignAssert(($result['result'] ?? null) !== 'success', 'request was accepted');
        assignAssert($ast->writes === [] && $go->writes === [], 'denied request performed writes');
        assignAssert([$ast->tables, $go->tables] === $before, 'denied request changed database state');
        assignAssert($logs === [], 'denied request produced a success audit entry');
    };
}
$cases['permitted assignment and audit identity'] = function () {
    [$result, $ast, $go, $logs] = runAssignment();
    assignAssert(($result['result'] ?? null) === 'success', 'permitted request failed');
    assignAssert(count($ast->tables['vicidial_campaign_agents']) === 1, 'expected exactly one campaign assignment');
    $assignment = $ast->tables['vicidial_campaign_agents'][0];
    assignAssert($assignment['user'] === 'agentA' && $assignment['campaign_id'] === 'CA', 'wrong campaign assignment');
    assignAssert($go->tables['users'][1]['location_id'] === 11 && $go->tables['users'][0]['location_id'] === 10 && $go->tables['users'][2]['location_id'] === 20, 'incorrect location side effects');
    assignAssert(count($ast->writes) === 1 && count($go->writes) === 1, 'unexpected assignment writes');
    assignAssert(count($logs) > 0, 'missing audit entry');
    foreach ($logs as $log) { assignAssert(($log[2] ?? null) === 'manager' && ($log[5] ?? null) === 'TENANT_A', 'audit identity was not derived from authenticated actor'); }
};
$failed = 0;
foreach ($cases as $name => $case) {
    try { $case(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: " . $e->getMessage() . "\n"; }
}
echo count($cases) . ' cases, ' . $failed . " failed\n";
exit($failed ? 1 : 0);
