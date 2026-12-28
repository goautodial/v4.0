<?php
// Run with: php tests/DbHandlerLicensedSeatsGuardTest.php

declare(strict_types=1);
require_once __DIR__ . '/../php/DbHandler.php';

class SeatGuardConnection
{
    public $setting = ['value' => '2'];
    public $countValue = '1';
    public $error = '';
    public $conditions = [];
    public $writes = [];
    public function where($field, $value, $operator = '=') { $this->conditions[] = [$field, $value, $operator]; return $this; }
    public function getOne($table, $columns = '*') {
        if ($table === 'settings') return $this->setting;
        if ($table === 'system_settings') return ['pass_hash_enabled' => 0];
        throw new RuntimeException('Unexpected table ' . $table);
    }
    public function getValue($table, $column, $limit = false) {
        if ($table !== 'vicidial_users' || $column !== 'count(*)') throw new RuntimeException('Unexpected count query');
        return $this->countValue;
    }
    public function getLastError() { return $this->error; }
    public function startTransaction() {}
    public function commit() {}
    public function rollback() {}
    public function insert($table, $data) { $this->writes[] = [$table, $data]; return 1; }
}
class SeatGuardHandler extends \creamy\DbHandler
{
    public function __construct() {}
    public function userExistsIdentifiedByName($name) { return false; }
    public function getSettingValueForKey($key, $context = CRM_SETTING_CONTEXT_CREAMY) { return false; }
}
function seatGuardCase($setting, $count, $role, $expected, $name = 'agent', $settingsError = '', $countError = ''): void
{
    $handler = new SeatGuardHandler();
    $settings = new SeatGuardConnection(); $settings->setting = $setting; $settings->error = $settingsError;
    $asterisk = new SeatGuardConnection(); $asterisk->countValue = $count; $asterisk->error = $countError;
    foreach (['dbConnector' => $settings, 'dbConnectorAsterisk' => $asterisk] as $property => $connection) {
        $ref = new ReflectionProperty(\creamy\DbHandler::class, $property);
        $ref->setAccessible(true); $ref->setValue($handler, $connection);
    }
    $result = $handler->createUser($name, 'password', 'a@example.test', '100', $role, 'avatar');
    if (($result === USER_CREATED_SUCCESSFULLY) !== $expected || count($asterisk->writes) !== (int) $expected) {
        throw new RuntimeException('Unexpected guard result: ' . json_encode([$setting, $count, $role, $name, $result]));
    }
    if ($settingsError === '' && !in_array($role, [true, [], '-1'], true)) {
        if (!in_array(['user', ['VDAD', 'VDCL', 'goAPI'], 'NOT IN'], $asterisk->conditions, true) || !in_array(['user_level', 4, '!='], $asterisk->conditions, true)) {
            throw new RuntimeException('Missing account count exclusions');
        }
    }
}
foreach ([
    [['value' => '2'], '1', '1', true],
    [['value' => '2'], '2', '1', false],
    [['value' => '2'], '3', '4', true],
    [['value' => '2'], '2', '1', true, 'VDAD'],
    [['value' => '0'], '900', '1', true],
    [null, '900', '1', true], // The supplied config explicitly sets unlimited seats.
    [['value' => 'bad'], '0', '1', false],
    [['value' => null], '0', '1', false],
    [['value' => '-1'], '0', '1', false],
    [['value' => '1e2'], '0', '1', false],
    [['value' => '0'], null, '1', false],
    [['value' => '0'], false, '1', false],
    [['value' => '0'], '-1', '1', false],
    [['value' => '0'], '0', true, false],
    [['value' => '0'], '0', [], false],
    [['value' => '0'], '0', '-1', false],
    [null, '0', '1', false, 'agent', 'database error'],
    [['value' => '0'], '0', '1', false, 'agent', '', 'database error'],
] as $case) seatGuardCase(...$case);
echo "DbHandler licensed seat guard tests passed.\n";
