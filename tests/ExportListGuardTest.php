<?php
// Run with: php tests/ExportListGuardTest.php
require_once __DIR__ . '/../php/ExportListGuard.php';
function guardExpect($condition, $message) { if (!$condition) throw new RuntimeException($message); }
class GuardTestDb {
    public $logs = [];
    public $locked = false;
    public $failLock = false;
    public $failCount = false;
    public $failInsert = false;
    public function rawQuery($sql, $params = null) {
        if (strpos($sql, 'GET_LOCK') !== false) {
            if ($this->failLock || $this->locked) return [['acquired' => 0]];
            $this->locked = true; return [['acquired' => 1]];
        }
        if (strpos($sql, 'RELEASE_LOCK') !== false) { $this->locked = false; return [['released' => 1]]; }
        if (strpos($sql, 'SELECT NOW()') !== false) return [['current_time' => '2026-01-01 00:00:00']];
        if (strpos($sql, 'COUNT(*)') !== false) {
            if ($this->failCount) return null;
            return [['total' => count(array_filter($this->logs, function ($row) use ($params) {
                return $row['user'] === $params[0] && $row['action'] === $params[1];
            }))]];
        }
        throw new RuntimeException('Unexpected query');
    }
    public function insert($table, $row) {
        if ($this->failInsert) return false;
        guardExpect($table === 'go_action_logs', 'Wrong audit table');
        $this->logs[] = $row; return true;
    }
}
$db = new GuardTestDb(); $guard = new ExportListGuard($db);
for ($i = 0; $i < ExportListGuard::LIMIT; $i++) {
    guardExpect($guard->admit('alice', '127.0.0.1', 'SALES', '123'), 'Valid request denied');
    guardExpect(!$db->locked, 'Lock not released');
}
guardExpect(!$guard->admit('alice', '127.0.0.1', 'SALES', '123'), 'Limit bypassed');
guardExpect($guard->admit('bob', '', '', '123'), 'Limit not per user');
guardExpect($db->logs[10]['action'] === 'LIST_EXPORT_RATE_DENIED', 'Denial not audited');
guardExpect($db->logs[0]['details'] === 'list_id=123', 'List not audited');
foreach (['failLock', 'failCount', 'failInsert'] as $failure) {
    $db = new GuardTestDb(); $db->$failure = true; $guard = new ExportListGuard($db);
    try { $guard->admit('alice', '', '', '123'); throw new RuntimeException('Failure allowed: ' . $failure); }
    catch (RuntimeException $e) { guardExpect(strpos($e->getMessage(), 'Failure allowed') === false, $e->getMessage()); }
    guardExpect(!$db->locked, 'Lock leaked on ' . $failure);
}
echo "Export list guard tests passed\n";
