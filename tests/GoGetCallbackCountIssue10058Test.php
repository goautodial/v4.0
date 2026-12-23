<?php
// Run with: php tests/GoGetCallbackCountIssue10058Test.php

function expectCallback($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

class CallbackCountTestDB
{
    public $conditions = [];
    public $writes = [];
    public $queries = [];
    public $lookups = [];
    public $hours = 0;
    private $count = 0;

    public function where($key, $value, $operator = '=')
    {
        $this->conditions[] = [$key, $value, $operator];
        return $this;
    }
    public function escape($value) { return $value; }
    public function update($table, $data)
    {
        $this->writes[] = [$table, $data, $this->conditions];
        $this->conditions = [];
    }
    public function getOne($table, $columns)
    {
        $this->lookups[] = [$table, $this->conditions];
        $this->conditions = [];
        $this->count = 1;
        if ($table === 'vicidial_campaigns' && $columns === 'callback_hours_block') {
            return ['callback_hours_block' => $this->hours];
        }
        if ($table === 'vicidial_campaigns') { return ['campaign_name' => 'Sales']; }
        if ($table === 'vicidial_list') {
            return ['phone_number' => '123', 'first_name' => 'Alice', 'last_name' => 'Customer', 'gmt_offset_now' => '0'];
        }
        throw new RuntimeException('Unexpected lookup: ' . $table);
    }
    public function rawQuery($sql, $params = [])
    {
        $this->queries[] = [$sql, $params];
        $this->count = 1;
        return [['user' => 'alice', 'lead_id' => 42, 'campaign_id' => 'CAMP',
            'callback_time' => '2026-01-01 12:00:00', 'entry_time' => '2026-01-01 11:00:00']];
    }
    public function getRowCount() { return $this->count; }
}

function get_settings($type, $db)
{
    $db->lookups[] = ['settings', []];
    return (object) ['agentonly_callback_campaign_lock' => $GLOBALS['callbackLock']];
}

$cases = [
    'missing' => [[], []],
    'self GET' => [['goUserID' => 'alice'], []],
    'self POST' => [[], ['goUserID' => 'alice']],
    'other GET' => [['goUserID' => 'bob'], []],
    'other POST' => [[], ['goUserID' => 'bob']],
    'conflicting GET and POST' => [['goUserID' => 'bob'], ['goUserID' => 'alice']],
    'array target' => [['goUserID' => ['bob']], []],
    'zero target' => [[], ['goUserID' => '0']],
    'no auth' => [[], []],
    'no API access' => [[], []],
    'no identity' => [[], []],
    'direct access' => [[], []],
    'bound special values' => [[], []],
    'no campaign lock' => [[], []],
    'hours filter' => [[], []],
];

if (isset($argv[1])) {
    try {
        expectCallback(isset($cases[$argv[1]]), 'Unknown test case');
        [$_GET, $_POST] = $cases[$argv[1]];
        $goUser = $argv[1] === 'bound special values' ? "alice' OR 1=1 --" : 'alice';
        $campaign = $argv[1] === 'bound special values' ? "CAMP' OR 1=1 --" : 'CAMP';
        $auth = $argv[1] === 'no auth' ? 0 : 1;
        $allowedAPIAccess = $argv[1] === 'no API access' ? 0 : 1;
        if ($argv[1] === 'no identity') { $goUser = ''; }
        if ($argv[1] === 'direct access') { unset($auth, $allowedAPIAccess, $goUser); }
        $GLOBALS['callbackLock'] = $argv[1] === 'no campaign lock' ? 0 : 1;
        $NOW_DATE = '2026-01-01';
        $astDB = new CallbackCountTestDB();
        $astDB->hours = $argv[1] === 'hours filter' ? 2 : 0;
        include __DIR__ . '/../goAPIv2/goAgent/goGetCallbackCount.php';

        if (in_array($argv[1], ['no auth', 'no API access', 'no identity', 'direct access'], true)) {
            expectCallback(($APIResult['result'] ?? null) === 'error', 'Unauthorized request must be denied');
            expectCallback($astDB->writes === [] && $astDB->queries === [] && $astDB->lookups === [], 'Denial must precede all database operations');
            echo "PASS {$argv[1]}\n";
            exit(0);
        }
        expectCallback(count($astDB->writes) === 1, 'Expected one stale callback update');
        [$table, $data, $conditions] = $astDB->writes[0];
        expectCallback($table === 'vicidial_callbacks' && $data === ['status' => 'INACTIVE'], 'Unexpected update');
        foreach ([['user', $goUser, '='], ['campaign_id', $campaign, '='],
            ['status', ['INACTIVE', 'DEAD'], 'NOT IN'], ['DATEDIFF(NOW(), callback_time)', '21', '>'],
            ['recipient', 'USERONLY', '=']] as $condition) {
            expectCallback(in_array($condition, $conditions, true), 'Missing update condition: ' . $condition[0]);
        }
        expectCallback(count($astDB->queries) === 3, 'Expected all, live and today queries');
        foreach ($astDB->queries as $index => [$query, $params]) {
            expectCallback(strpos($query, 'user=?') !== false && $params[0] === $goUser, 'Callback query must bind authenticated identity');
            expectCallback(strpos($query, $goUser) === false && strpos($query, $campaign) === false, 'Identity and campaign must not be interpolated');
            $expected = [$goUser];
            if ($GLOBALS['callbackLock']) {
                expectCallback(strpos($query, 'campaign_id=?') !== false, 'Campaign lock must use a placeholder');
                $expected[] = $campaign;
            } else {
                expectCallback(strpos($query, 'campaign_id=?') === false, 'Disabled campaign lock must not filter reads');
            }
            if ($astDB->hours) {
                expectCallback(strpos($query, 'entry_time < ?') !== false, 'Hours filter must use a placeholder');
                $expected[] = $params[count($expected)];
                expectCallback((bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', end($expected)), 'Hours parameter must be a timestamp');
            }
            if ($index === 2) { $expected[] = '2026-01-01 00:00:00'; $expected[] = '2026-01-01 23:59:59'; }
            expectCallback($params === $expected, 'Unexpected query parameters');
            expectCallback(strpos($query, "recipient='USERONLY'") !== false, 'Callback query must remain USERONLY');
        }
        expectCallback(($APIResult['result'] ?? null) === 'success', 'Expected successful response');
        foreach (['callback_count' => 'all_callbacks', 'callback_live' => 'live_callbacks', 'callback_today' => 'today_callbacks'] as $count => $rows) {
            expectCallback($APIResult['data'][$count] === 1, 'Expected callback count for ' . $count);
            expectCallback($APIResult['data'][$rows][0]['user'] === 'alice', 'Expected own callback in ' . $rows);
            expectCallback($APIResult['data'][$rows][0]['cust_name'] === 'Alice Customer', 'Expected enriched callback');
        }
        echo "PASS {$argv[1]}\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, "FAIL {$argv[1]}: {$e->getMessage()}\n");
        exit(1);
    }
}

$failed = 0;
foreach (array_keys($cases) as $name) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name), $status);
    if ($status !== 0) { $failed++; }
}
echo count($cases) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
