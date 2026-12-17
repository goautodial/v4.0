<?php
// Run with: php tests/GoGetLoginInfoSecurityTest.php

function loginInfoExpect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

class LoginInfoTestDB
{
    public $count = 0;
    public $lookups = [];
    private $conditions = [];
    private $phoneExists;

    public function __construct($phoneExists = true) { $this->phoneExists = $phoneExists; }
    public function escape($value) { return $value; }
    public function where($key, $value, $operator = '=') { $this->conditions[$key] = $value; return $this; }
    public function orderBy(...$args) { return $this; }
    public function join(...$args) { return $this; }
    public function groupBy(...$args) { return $this; }
    public function getRowCount() { return $this->count; }
    public function rawQuery(...$args) { return []; }
    public function getValue(...$args) { $this->conditions = []; return '18'; }
    public function get(...$args) { $this->conditions = []; $this->count = 0; return []; }
    public function getOne($table, $columns = null)
    {
        $conditions = $this->conditions;
        $this->conditions = [];
        $this->lookups[] = [$table, $conditions];
        $this->count = 1;
        if ($table === 'vicidial_users') {
            $user = $conditions['user'] ?? '';
            return ['user' => $user, 'pass' => 'user-password', 'pass_hash' => 'user-hash',
                'phone_login' => 'phone100', 'phone_pass' => 'user-phone-password', 'full_name' => ucfirst($user),
                'user_group' => 'SALES', 'user_level' => 1, 'scheduled_callbacks' => '1',
                'closer_campaigns' => '', 'preset_contact_search' => 'ENABLED'];
        }
        if ($table === 'phones') {
            if (!$this->phoneExists) { $this->count = 0; return null; }
            $row = ['extension' => '100', 'dialplan_number' => '100', 'server_ip' => '10.0.0.1',
                'login' => 'phone100', 'protocol' => 'SIP', 'ext_context' => 'default',
                'on_hook_agent' => 'N', 'enable_sipsak_messages' => 0,
                'ASTmgrSECRET' => 'manager-secret-value', 'DBX_pass' => 'dbx-secret-value',
                'DBY_pass' => 'dby-secret-value', 'login_pass' => 'login-secret-value',
                'conf_secret' => 'conference-secret-value', 'pass' => 'phone-secret-value'];
            // Simulate the database projection, so removing a column is tested too.
            $selected = array_map('trim', explode(',', $columns));
            return array_intersect_key($row, array_flip($selected));
        }
        if ($table === 'system_settings') {
            return $columns === 'pass_hash_enabled' ? null : ['allow_sipsak_messages' => 0, 'user_territories_active' => 0];
        }
        if ($table === 'vicidial_campaigns') {
            $row = [];
            foreach (explode(',', $columns) as $column) {
                $parts = preg_split('/\s+AS\s+/i', trim($column));
                $row[trim(end($parts))] = '';
            }
            return array_merge($row, ['campaign_id' => 'CAMP', 'dial_method' => 'MANUAL', 'campaign_allow_inbound' => 'N', 'allow_closers' => 'N']);
        }
        if (in_array($table, ['vicidial_agent_log', 'vicidial_session_data', 'go_campaigns', 'settings'], true)) {
            $this->count = 0;
            return null;
        }
        throw new RuntimeException('Unexpected query: ' . $table);
    }
}

function go_get_groupid($user, $db) { return 'SALES'; }
function check_agent_login($db, $user) { return true; }
function get_settings($type, $db, ...$args)
{
    if ($type === 'hotkeys') { return []; }
    if ($type === 'usergroup') { return (object) ['agent_status_viewable_groups' => '', 'agent_status_view_time' => 'N']; }
    throw new RuntimeException('Unexpected settings: ' . $type);
}
function error_handle($code) { return 'Error ' . $code; }

function runLoginInfo($target, $sessionUser = 'alice', $phoneExists = true, $authenticated = true)
{
    $astDB = new LoginInfoTestDB($phoneExists);
    $goDB = new LoginInfoTestDB();
    $goUser = 'alice';
    $auth = $authenticated ? 1 : 0;
    $allowedAPIAccess = $authenticated ? 1 : 0;
    $_REQUEST = ['goUserID' => $target, 'session_user' => $sessionUser, 'goCampaign' => 'CAMP', 'isPBP' => 'N'];
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goAgent/goGetLoginInfo.php');
    $source = preg_replace('~include_once\s*\(__DIR__\s*\.\s*"/goAPI\.php"\s*\);~', '', $source, 1, $replaced);
    loginInfoExpect($replaced === 1, 'Could not isolate API dispatcher bootstrap');
    eval('?>' . $source);
    return [$APIResult, $astDB];
}

function assertPhoneSecretsAbsent($result)
{
    $phone = $result['data']['phone_info'] ?? null;
    loginInfoExpect(is_array($phone), 'Expected phone_info in successful response');
    foreach (['ASTmgrSECRET', 'DBX_pass', 'DBY_pass', 'login_pass', 'conf_secret', 'pass'] as $key) {
        loginInfoExpect(!array_key_exists($key, $phone), 'phone_info must not contain ' . $key);
    }
    $encoded = json_encode($result);
    loginInfoExpect($encoded !== false, 'Response must be JSON encodable');
    foreach (['manager-secret-value', 'dbx-secret-value', 'dby-secret-value', 'login-secret-value', 'conference-secret-value', 'phone-secret-value'] as $secret) {
        loginInfoExpect(strpos($encoded, $secret) === false, 'Response leaked ' . $secret);
    }
}

$tests = [];
foreach (['alice', 'bob'] as $sessionUser) {
    $tests['cross-user request denied with session_user ' . $sessionUser] = function () use ($sessionUser) {
        list($result, $db) = runLoginInfo('bob', $sessionUser);
        loginInfoExpect(($result['result'] ?? null) !== 'success', 'Cross-user request must be denied');
        loginInfoExpect(!isset($result['data']['user_info']) && !isset($result['data']['phone_info']), 'Denial must not return target data');
        foreach ($db->lookups as $lookup) {
            loginInfoExpect($lookup[0] !== 'vicidial_users' && $lookup[0] !== 'phones', 'Denied request must not look up target data');
        }
    };
}
$tests['unverified identity cannot access own user data'] = function () {
    list($result, $db) = runLoginInfo('alice', 'alice', true, false);
    loginInfoExpect(($result['result'] ?? null) !== 'success', 'Unauthenticated request must be denied');
    loginInfoExpect(empty($db->lookups), 'Unauthenticated request must not look up target data');
};
$tests['self lookup preserves required data and removes phone secrets'] = function () {
    list($result) = runLoginInfo('alice');
    loginInfoExpect(($result['result'] ?? null) === 'success', 'Self lookup must succeed');
    loginInfoExpect(($result['data']['user_info']['user'] ?? null) === 'alice', 'User identity must remain available');
    loginInfoExpect(($result['data']['phone_info']['extension'] ?? null) === '100', 'Phone extension must remain available');
    loginInfoExpect(($result['data']['phone_info']['login'] ?? null) === 'phone100', 'Phone login must remain available');
    loginInfoExpect(($result['data']['phone_info']['server_ip'] ?? null) === '10.0.0.1', 'Phone server must remain available');
    loginInfoExpect(($result['data']['phone_info']['protocol'] ?? null) === 'SIP', 'Phone protocol must remain available');
    loginInfoExpect(($result['data']['default_settings']['SIP_user'] ?? null) === 'SIP/100', 'Derived SIP user must remain available');
    assertPhoneSecretsAbsent($result);
};
$tests['missing phone fallback does not expose secret keys'] = function () {
    list($result) = runLoginInfo('alice', 'alice', false);
    loginInfoExpect(($result['result'] ?? null) === 'success', 'Self lookup with missing phone must succeed');
    loginInfoExpect(array_key_exists('extension', $result['data']['phone_info'] ?? []), 'Fallback must retain phone extension field');
    assertPhoneSecretsAbsent($result);
};

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n"); }
}
echo count($tests) . ' tests, ' . $failed . " failures\n";
exit($failed ? 1 : 0);
