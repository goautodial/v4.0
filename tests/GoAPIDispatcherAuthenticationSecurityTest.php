<?php
// Run with: php tests/GoAPIDispatcherAuthenticationSecurityTest.php

function dispatcherExpect($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

class DispatcherAuthTestDB
{
    private $row;
    private $hashEnabled;
    public function __construct($row, $hashEnabled) { $this->row = $row; $this->hashEnabled = $hashEnabled; }
    public function where($column, $value) { return $this; }
    public function getOne($table, $columns)
    {
        return $table === 'system_settings' ? ['pass_hash_enabled' => $this->hashEnabled] : $this->row;
    }
}

function dispatcherResult($source, $row, $password, $hashEnabled)
{
    $astDB = new DispatcherAuthTestDB($row, $hashEnabled);
    $goUser = 'test-user';
    $goPass = $password;
    $goAction = 'nonexistent-test-action';
    $start = strpos($source, '    /* check credentials */');
    $end = strpos($source, 'if (!isset($userResponseType)', $start);
    dispatcherExpect($start !== false && $end !== false, 'Unable to isolate dispatcher authentication');
    eval(substr($source, $start, $end - $start));
    return [$check_result, $apiresults['message']];
}

$root = __DIR__ . '/../goAPIv2';
$shared = realpath($root . '/goAPI.php');
$paths = glob($root . '/*/goAPI.php');
$paths[] = $root . '/goAPI.php';
$hash = password_hash('secret', PASSWORD_BCRYPT);
$emptyHash = password_hash('', PASSWORD_BCRYPT);
$cases = [
    [null, '', 0, 0],
    [false, '', 0, 0],
    [[], '', 0, 0],
    [['pass' => ''], '', 0, 0],
    [['pass' => null], '', 0, 0],
    [['pass' => 'secret'], '', 0, 0],
    [['pass' => ''], 'secret', 0, 0],
    [['pass' => 'secret'], 'wrong', 0, 0],
    [['pass' => 'secret'], 'secret', 0, 1],
    [['pass' => '0'], '0', 0, 1],
    [null, '', 1, 0],
    [['pass_hash' => ''], '', 1, 0],
    [['pass_hash' => $hash], 'wrong', 1, 0],
    [['pass_hash' => $hash], 'secret', 1, 1],
    [['pass_hash' => $hash], $hash, 1, 1],
    [['pass_hash' => $emptyHash], '', 1, 1],
];
$count = 0;
foreach ($paths as $path) {
    if (realpath($path) !== $shared) { continue; }
    $source = file_get_contents($path);
    foreach ($cases as $index => [$row, $password, $enabled, $expected]) {
        [$actual, $message] = dispatcherResult($source, $row, $password, $enabled);
        dispatcherExpect($actual === $expected, "$path: case $index returned $actual, expected $expected");
        dispatcherExpect($message === ($expected ? 'Command Not Found' : 'Invalid Username/Password'), "$path: case $index dispatched incorrectly");
    }
    $count++;
}
dispatcherExpect($count > 1, 'Expected shared dispatcher entry points');
echo "Dispatcher authentication tests passed for $count entry points.\n";
