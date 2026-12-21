<?php
// Run with: php tests/GoAddUserIssue10088SecurityTest.php

declare(strict_types=1);

function expectAddUser($condition, $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

class AddUserTestDB
{
    public $count = 0;
    public $row;
    public $hashEnabled;
    public $conditions = [];
    public $inserts = [];
    public function __construct($row, $hashEnabled) { $this->row = $row; $this->hashEnabled = $hashEnabled; }
    public function escape($value) { return $value; }
    public function where($column, $value, $operator = '=') { $this->conditions[$column] = $value; return $this; }
    public function getOne($table, $columns = '*')
    {
        $conditions = $this->conditions; $this->conditions = [];
        $this->count = 1;
        if ($table === 'system_settings') { return ['pass_hash_enabled' => $this->hashEnabled, 'pass_cost' => 10, 'pass_key' => '']; }
        if ($table === 'vicidial_users') {
            if (isset($conditions['user']) && $conditions['user'] === 'admin') { $this->count = $this->row ? 1 : 0; return $this->row; }
            if ($columns === 'user_id') { return ['user_id' => 42]; }
            if ($columns === 'user' && $this->inserts) { return ['user' => 'newuser']; }
            $this->count = 0; return null;
        }
        if ($table === 'vicidial_user_groups') { return ['user_group' => 'target']; }
        if ($table === 'servers') { return ['server_ip' => '127.0.0.1']; }
        if ($table === 'user_access_group') { return ['group_level' => 1]; }
        if ($table === 'settings') { return ['value' => '0']; }
        throw new RuntimeException('Unexpected table ' . $table);
    }
    public function getRowCount() { return $this->count; }
    public function getValue($table, $column, $limit = null) { $this->conditions = []; return 0; }
    public function insert($table, $data) { $this->inserts[] = [$table, $data]; return true; }
    public function getLastQuery() { return 'query'; }
}
function error_handle($code, ...$args) { return $code; }
function log_action(...$args) { $GLOBALS['addUserLogs'][] = $args; }
function encrypt_passwd($pass, $cost, $key) { return 'new-hash'; }
define('DEFAULT_USERS', []);

function runAddUser($row, $password, $hashEnabled = 0, $request = []): array
{
    $astDB = new AddUserTestDB($row, $hashEnabled);
    $goDB = new AddUserTestDB(null, 0);
    $kamDB = new AddUserTestDB(null, 0);
    $goUser = 'admin'; $goPass = $password; $check_result = 1;
    $ha1 = ''; $ha1b = '';
    $log_user = 'forged'; $log_group = 'forged-group'; $log_ip = '127.0.0.1';
    $config = ['licensedSeats' => 0];
    $_REQUEST = array_merge(['user' => 'newuser', 'pass' => 'newpass', 'phone_login' => '1000', 'full_name' => 'New User', 'user_group' => 'target', 'active' => 'Y', 'server_ip' => '127.0.0.1', 'seats' => 1, 'log_user' => 'forged'], $request);
    $GLOBALS['addUserLogs'] = [];
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goUsers/goAddUser.php');
    $source = preg_replace('~include_once\s*\(__DIR__\s*\.\s*"/[^"]+"\);~', '', $source);
    eval('?>' . $source);
    return [$apiresults, $astDB->inserts, $goDB->inserts, $kamDB->inserts, $GLOBALS['addUserLogs']];
}

$hash = password_hash('secret', PASSWORD_BCRYPT);
$account = ['user' => 'admin', 'user_group' => 'trusted-group', 'user_level' => '9', 'pass' => 'secret', 'pass_hash' => $hash];
foreach ([
    'missing account' => [null, 'secret', 0],
    'wrong plaintext' => [$account, 'wrong', 0],
    'wrong hash password' => [$account, 'wrong', 1],
    'level 8' => [array_merge($account, ['user_level' => '8']), 'secret', 0],
    'level 10' => [array_merge($account, ['user_level' => '10']), 'secret', 0],
    'malformed level' => [array_merge($account, ['user_level' => '9admin']), 'secret', 0],
    'missing group' => [array_diff_key($account, ['user_group' => true]), 'secret', 0],
    'empty stored password' => [array_merge($account, ['pass' => '']), 'secret', 0],
    'invalid hash' => [array_merge($account, ['pass_hash' => 'secret']), 'secret', 1],
] as $name => [$row, $password, $enabled]) {
    [$result, $ast, $go, $kam, $logs] = runAddUser($row, $password, $enabled);
    expectAddUser(($result['code'] ?? '') === '10001' && !$ast && !$go && !$kam && !$logs, $name . ': authorization failed');
}
foreach ([['secret', 0], ['secret', 1], [$hash, 1]] as [$password, $enabled]) {
    [$result, $ast, $go, $kam, $logs] = runAddUser($account, $password, $enabled);
    expectAddUser(($result['result'] ?? '') === 'success' && count($ast) === 2 && count($go) === 1 && count($kam) === 1, 'authorized creation failed');
    expectAddUser(count($logs) === 4, 'expected audit entries');
    foreach ($logs as $log) { expectAddUser($log[2] === 'admin' && $log[5] === 'trusted-group', 'forged audit identity used'); }
}
[$result, $ast] = runAddUser($account, 'secret', 0, ['active' => 'invalid']);
expectAddUser(($result['code'] ?? '') === '41006' && !$ast, 'validation behavior changed');

$endpoint = realpath(__DIR__ . '/../goAPIv2/goUsers/goAddUser.php');
$process = proc_open([PHP_BINARY, '-r', '$_SERVER["SCRIPT_FILENAME"] = $argv[1]; include $argv[1]; echo "REACHED";', $endpoint], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
expectAddUser(is_resource($process), 'could not start direct invocation fixture');
$output = stream_get_contents($pipes[1]); fclose($pipes[1]);
$errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
$status = proc_close($process);
expectAddUser($status === 0 && $output === '' && $errors === '', 'direct invocation not blocked: ' . $output . $errors);
echo "goAddUser issue 10088 security tests passed.\n";
