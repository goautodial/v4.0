<?php
// Run with: php tests/LicensedUserSeatsTest.php

declare(strict_types=1);
require __DIR__ . '/GoAddUserIssue10088SecurityTest.php';

class LicensedSeatsDB extends AddUserTestDB
{
    public $license = '0';
    public $userCount = 0;
    public function getValue($table, $column, $limit = null) { $this->conditions = []; return $this->userCount; }
    public function getOne($table, $columns = '*')
    {
        if ($table === 'settings' && ($this->conditions['setting'] ?? '') === 'GO_licensed_seats') {
            $this->conditions = []; $this->count = 1; return ['value' => $this->license];
        }
        if ($table === 'vicidial_users' && $columns === 'user' && ($this->conditions['user'] ?? '') !== 'admin') {
            $user = $this->conditions['user'] ?? ''; $this->conditions = [];
            foreach ($this->inserts as [$insertTable, $data]) {
                if ($insertTable === 'vicidial_users' && $data['user'] === $user) { $this->count = 1; return ['user' => $user]; }
            }
            $this->count = 0; return null;
        }
        return parent::getOne($table, $columns);
    }
}

function runLicensedSeats($limit, $count, $seats): array
{
    $account = ['user' => 'admin', 'user_group' => 'trusted-group', 'user_level' => '9', 'pass' => 'secret', 'pass_hash' => ''];
    $astDB = new LicensedSeatsDB($account, 0); $astDB->userCount = $count;
    $goDB = new LicensedSeatsDB(null, 0); $goDB->license = $limit;
    $kamDB = new LicensedSeatsDB(null, 0);
    $goUser = 'admin'; $goPass = 'secret'; $ha1 = ''; $ha1b = '';
    $config = ['licensedSeats' => '0'];
    $_REQUEST = ['user' => 'agent1', 'pass' => 'newpass', 'phone_login' => '1000', 'full_name' => 'Agent 1', 'user_group' => 'target', 'active' => 'Y', 'server_ip' => '127.0.0.1', 'seats' => $seats];
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goUsers/goAddUser.php');
    $source = preg_replace('~include_once\s*\(__DIR__\s*\.\s*"/[^"]+"\);~', '', $source);
    eval('?>' . $source);
    return [$apiresults, array_values(array_filter($astDB->inserts, fn($insert) => $insert[0] === 'vicidial_users'))];
}

foreach ([
    ['3', 2, '1', 'success', 1],
    ['3', 3, '1', '10004', 0],
    ['3', 1, '2', 'success', 2],
    ['3', 1, '3', '10004', 0],
    ['3', 4, '1', '10004', 0],
    ['0', 4, '2', 'success', 2],
    ['bad', 0, '1', '10004', 0],
    ['3', null, '1', '10004', 0],
    ['3', 0, '0', '41006', 0],
    ['3', 0, '-1', '41006', 0],
    ['3', 0, '1.5', '41006', 0],
    ['3', 0, '1e2', '41006', 0],
    ['3', 0, [], '41006', 0],
    ['3', 0, '999999999999999999999999999999', '41006', 0],
] as [$limit, $count, $seats, $expected, $writes]) {
    [$result, $inserts] = runLicensedSeats($limit, $count, $seats);
    expectAddUser(($result['code'] ?? $result['result']) === $expected && count($inserts) === $writes,
        'Seat case failed: ' . json_encode([$limit, $count, $seats, $result, count($inserts)]));
}
echo "Licensed user seat tests passed.\n";
