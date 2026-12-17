<?php
// Run with: php tests/GoGetAllAreacodesSecurityTest.php

function areaExpect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

class AreaCodeTestDB
{
    public $count = 0;
    public $orders = [];
    public $conditions = [];
    public $queries = [];
    public $userLevel = 9;
    public $allowedCampaigns = 'ALL-CAMPAIGN';
    public $tenant = false;

    // Model real_escape_string sufficiently to detect values escaped before binding.
    public function escape($value) { return addslashes($value); }
    public function where($column, $value, $operator = '=') { $this->conditions[] = ['where', $column, $value, $operator]; return $this; }
    public function orWhere($column, $value, $operator = '=') { $this->conditions[] = ['orWhere', $column, $value, $operator]; return $this; }
    public function orderBy($column, $direction = 'DESC', $custom = null) { $this->orders[] = [$column, $direction, $custom]; return $this; }
    public function join(...$args) { return $this; }
    public function getRowCount() { return $this->count; }
    public function getOne($table, $columns = null)
    {
        $this->count = 1;
        $this->conditions = [];
        if ($table === 'vicidial_users') { return ['user' => 'goAPI', 'user_level' => $this->userLevel]; }
        if ($table === 'vicidial_user_groups') { return ['allowed_campaigns' => $this->allowedCampaigns]; }
        throw new RuntimeException('Unexpected lookup: ' . $table);
    }
    public function get($table, $limit = null, $columns = null, ...$args)
    {
        $this->queries[] = [$table, $limit, $columns];
        $this->count = 0;
        return [];
    }
}

function checkIfTenant($group, $db) { return $db->tenant; }
function error_handle($code) { return 'Error ' . $code; }

function runAreaCodes($request, $group = 'ADMIN', $tenant = false, $userLevel = 9, $allowedCampaigns = 'ALL-CAMPAIGN')
{
    $astDB = new AreaCodeTestDB();
    $astDB->userLevel = $userLevel;
    $astDB->allowedCampaigns = $allowedCampaigns;
    $goDB = new AreaCodeTestDB();
    $goDB->tenant = $tenant;
    $goUser = 'goAPI';
    $goPass = 'api-hash';
    $log_user = 'admin';
    $log_group = $group;
    $_REQUEST = $request;
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goAreacodes/goGetAllAreacodes.php');
    $source = preg_replace('~include_once\s*\(__DIR__\s*\.\s*"/goAPI\.php"\s*\);~', '', $source, 1, $replaced);
    areaExpect($replaced === 1, 'Could not isolate API dispatcher bootstrap');
    eval('?>' . $source);
    return [$apiresults, $astDB];
}

function assertSafeOrder($db)
{
    areaExpect(count($db->queries) === 1, 'Expected area code query');
    areaExpect(count($db->orders) === 1, 'Expected exactly one sort');
    list($column, $direction, $custom) = $db->orders[0];
    $allowed = ['campaign_id', 'campaign_name', 'areacode', 'outbound_cid', 'active', 'cid_description', 'call_count_today'];
    $qualified = ['vcid.campaign_id', 'vc.campaign_name', 'vcid.areacode', 'vcid.outbound_cid', 'vcid.active', 'vcid.cid_description', 'vcid.call_count_today'];
    areaExpect(in_array($column, array_merge($allowed, $qualified), true), 'Unsafe sort column: ' . var_export($column, true));
    areaExpect(is_string($direction) && in_array(strtoupper($direction), ['ASC', 'DESC'], true), 'Unsafe sort direction');
    areaExpect($custom === null, 'Unexpected custom sort expression');
}

$tests = [];
$tests['default ordering is safe'] = function () {
    list(, $db) = runAreaCodes([]);
    assertSafeOrder($db);
};
foreach (['campaign_id', 'campaign_name', 'areacode', 'outbound_cid', 'active', 'cid_description', 'call_count_today'] as $column) {
    foreach (['asc', 'desc'] as $direction) {
        $tests['valid sort ' . $column . ' ' . $direction] = function () use ($column, $direction) {
            list(, $db) = runAreaCodes(['order' => $column, 'dir' => $direction]);
            assertSafeOrder($db);
            $actual = $db->orders[0][0];
            areaExpect($actual === $column || $actual === ($column === 'campaign_name' ? 'vc.' : 'vcid.') . $column, 'Requested column must be preserved');
            areaExpect(strtoupper($db->orders[0][1]) === strtoupper($direction), 'Requested direction must be preserved');
        };
    }
}
foreach (['campaign_id DESC, (SELECT SLEEP(1))', 'campaign_id; DROP TABLE vicidial_users', 'vcid.campaign_id /*', 'RAND()', 'password'] as $payload) {
    $tests['malicious column ' . $payload] = function () use ($payload) {
        list(, $db) = runAreaCodes(['order' => $payload, 'dir' => 'asc']);
        assertSafeOrder($db);
    };
}
foreach (['ASC, (SELECT SLEEP(1))', 'DESC; DROP TABLE vicidial_users', 'ASC -- '] as $payload) {
    $tests['malicious direction ' . $payload] = function () use ($payload) {
        list(, $db) = runAreaCodes(['order' => 'areacode', 'dir' => $payload]);
        assertSafeOrder($db);
    };
}
$tests['search is passed as a bound value without pre-escaping'] = function () {
    $search = "O'Reilly\\test' OR 1=1 -- ";
    list(, $db) = runAreaCodes(['search' => $search]);
    assertSafeOrder($db);
    areaExpect($db->conditions === [areaSearchCondition($search)], 'Search must be grouped and bound unchanged for every column');
};

function areaSearchCondition($search)
{
    return ['where', '(vcid.campaign_id = ? OR vc.campaign_name = ? OR vcid.areacode = ? OR vcid.outbound_cid = ?)', [$search, $search, $search, $search], '='];
}

foreach ([['tenant', true, 8], ['non-tenant group', false, 9]] as $case) {
    list($name, $tenant, $level) = $case;
    $tests[$name . ' restriction remains ANDed with grouped search'] = function () use ($tenant, $level) {
        list(, $db) = runAreaCodes(['search' => 'match'], 'SALES', $tenant, $level);
        areaExpect($db->conditions === [
            ['where', '(user_group = ? OR user_group = ?)', ['SALES', '---ALL---'], '='],
            areaSearchCondition('match'),
        ], 'Group restriction and grouped search must be separate AND conditions');
    };
}
$tests['allowed campaigns remain ANDed with grouped search'] = function () {
    list(, $db) = runAreaCodes(['search' => 'match'], 'SALES', false, 8, 'CAMP1 CAMP2');
    areaExpect($db->conditions === [
        ['where', 'vcid.campaign_id', ['CAMP1', 'CAMP2'], 'in'],
        areaSearchCondition('match'),
    ], 'Allowed campaigns and grouped search must be separate AND conditions');
};

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
