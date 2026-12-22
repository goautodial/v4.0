<?php
// Run with: php tests/GoClearAPIFieldIssue10076SecurityTest.php

function clearFieldExpect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

function check_agent_login($db, $user) { return $db->loggedIn; }
function get_settings($type, $db, ...$args)
{
    if ($type !== 'user') { throw new RuntimeException('Unexpected settings lookup'); }
    return (object) ['user' => $args[0]];
}

class ClearFieldTestDB
{
    public $loggedIn;
    public $writes = [];
    public $conditions = [];

    public function __construct($loggedIn) { $this->loggedIn = $loggedIn; }
    public function escape($value) { return $value; }
    public function where($key, $value, $operator = '=')
    {
        $this->conditions[] = [$key, $value, $operator];
        return $this;
    }
    public function update($table, $data, $limit = null)
    {
        $this->writes[] = ['update', $table, $data, $this->conditions];
        $this->conditions = [];
        return true;
    }
    public function rawQuery($sql, $params = [])
    {
        $this->writes[] = ['rawQuery', $sql, $params];
        return true;
    }
}

function runClearField($get, $post, $user = 'alice', $loggedIn = true, $authenticated = true)
{
    $_GET = $get;
    $_POST = $post;
    $_REQUEST = array_merge($get, $post);
    $goUser = $user;
    $auth = $authenticated ? 1 : 0;
    $allowedAPIAccess = $authenticated ? 1 : 0;
    $astDB = new ClearFieldTestDB($loggedIn);
    $APIResult = null;
    include __DIR__ . '/../goAPIv2/goAgent/goClearAPIField.php';
    return [$APIResult, $astDB];
}

function expectClearWrite($db, $user)
{
    clearFieldExpect(count($db->writes) === 1, 'Expected exactly one write');
    $write = $db->writes[0];
    if ($write[0] === 'update') {
        clearFieldExpect($write[1] === 'vicidial_live_agents', 'Must update only live agents');
        clearFieldExpect($write[2] === ['external_transferconf' => ''], 'Must clear only the selected supported field to an empty string');
        clearFieldExpect(in_array(['user', $user, '='], $write[3], true), 'User must be a bound equality condition');
    } else {
        clearFieldExpect((bool) preg_match('/^\s*UPDATE\s+`?vicidial_live_agents`?\s+SET\s+`?external_transferconf`?\s*=\s*\?\s+WHERE\s+`?user`?\s*=\s*\?\s*;?\s*$/i', $write[1]), 'Raw SQL must use placeholders for both values');
        clearFieldExpect($write[2] === ['', $user], 'Raw SQL must bind the empty value and authenticated user');
    }
}

$tests = [];
foreach (['GET', 'POST'] as $method) {
    $tests['supported field via ' . $method] = function () use ($method) {
        $input = ['goComments' => 'external_transferconf'];
        [$result, $db] = runClearField($method === 'GET' ? $input : [], $method === 'POST' ? $input : []);
        clearFieldExpect(($result['result'] ?? null) === 'success', 'Supported field must succeed');
        expectClearWrite($db, 'alice');
    };
}

$invalid = [
    'missing' => [], 'empty' => ['goComments' => ''], 'array' => ['goComments' => ['external_transferconf']],
    'whitespace' => ['goComments' => ' external_transferconf'],
    'case change' => ['goComments' => 'EXTERNAL_TRANSFERCONF'],
    'injection' => ['goComments' => "external_transferconf = '', user = 'bob' -- "],
    'backtick injection' => ['goComments' => 'external_transferconf` = ? WHERE 1=1 -- '],
    'qualified identifier' => ['goComments' => 'vicidial_live_agents.external_transferconf'],
    'secret identifier' => ['goComments' => 'pass'],
    'phone secret' => ['goComments' => 'phone_pass'],
    'identity column' => ['goComments' => 'user'],
    'unrelated column' => ['goComments' => 'status'],
];
foreach ($invalid as $name => $input) {
    $tests['reject ' . $name] = function () use ($input) {
        [$result, $db] = runClearField([], $input);
        clearFieldExpect(($result['result'] ?? null) === 'error', 'Invalid field must return an error');
        clearFieldExpect($db->writes === [], 'Invalid field must not cause any write');
    };
}

$tests['logged out agent cannot write'] = function () {
    [$result, $db] = runClearField([], ['goComments' => 'external_transferconf'], 'alice', false);
    clearFieldExpect(($result['result'] ?? null) === 'error', 'Logged out agent must be denied');
    clearFieldExpect($db->writes === [], 'Logged out agent must not cause any write');
};
$tests['unauthenticated agent cannot write'] = function () {
    [$result, $db] = runClearField([], ['goComments' => 'external_transferconf'], 'alice', true, false);
    clearFieldExpect(($result['result'] ?? null) === 'error', 'Unauthenticated agent must be denied');
    clearFieldExpect($db->writes === [], 'Unauthenticated agent must not cause any write');
};
$tests['spoofed request target cannot redirect the write'] = function () {
    $input = ['goComments' => 'external_transferconf', 'goUser' => 'bob', 'goUserID' => 'bob', 'session_user' => 'bob'];
    [$result, $db] = runClearField([], $input);
    clearFieldExpect(($result['result'] ?? null) === 'success', 'Supported self clear should succeed');
    expectClearWrite($db, 'alice');
};
$tests['user value is passed as data, not SQL'] = function () {
    $user = "alice' OR '1'='1";
    [$result, $db] = runClearField([], ['goComments' => 'external_transferconf'], $user);
    clearFieldExpect(($result['result'] ?? null) === 'success', 'Supported field should accept the authenticated user as a value');
    expectClearWrite($db, $user);
};

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
