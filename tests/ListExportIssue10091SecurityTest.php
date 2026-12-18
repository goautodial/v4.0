<?php
// Run with: php tests/ListExportIssue10091SecurityTest.php
function exportExpect($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
function error_handle($code) { return 'Error ' . $code; }
class ExportSecurityDB {
    public $account = ['user' => 'api', 'user_level' => 9, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $conditions = [];
    public $queries = [];
    public function where($key, $value) { $this->conditions[$key] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $where = $this->conditions; $this->conditions = []; $this->queries[] = [$table, $where];
        if ($table === 'vicidial_users') { return $this->account; }
        if ($table === 'vicidial_lists') { return $where === ['list_id' => '123', 'user_group' => 'SALES'] ? ['list_id' => '123'] : null; }
        if ($table === 'vicidial_list') { return ['row_count' => 0]; }
        if ($table === 'system_settings') { return ['custom_fields_enabled' => 0]; }
        throw new RuntimeException('Unexpected table: ' . $table);
    }
    public function rawQuery($sql) { $this->queries[] = ['raw', $sql]; return []; }
}
function runExportAction($action, $db, $request, $password = 'secret', $checked = 1, $settings = ['pass_hash_enabled' => 0]) {
    $astDB = $db; $goUser = 'api'; $goPass = $password; $check_result = $checked; $system_settings = $settings;
    $log_user = 'forged'; $log_group = 'OTHER'; $_REQUEST = $request;
    $path = __DIR__ . '/../goAPIv2/goLists/' . $action . '.php';
    $source = file_get_contents($path);
    $source = str_replace('include_once (__DIR__ . "/goAPI.php");', '', $source);
    $source = str_replace('__DIR__', var_export(dirname(realpath($path)), true), $source);
    eval('?>' . $source);
    return $apiresults;
}
foreach (['goListExport', 'goListExportCountRows'] as $action) {
    $path = __DIR__ . '/../goAPIv2/goLists/' . $action . '.php';
    exportExpect(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)) === 'Direct access denied', 'Direct access allowed');
    foreach ([['', 1], ['wrong', 1], ['secret', 0]] as [$password, $checked]) {
        $db = new ExportSecurityDB();
        exportExpect((runExportAction($action, $db, ['list_id' => '123'], $password, $checked)['code'] ?? '') === '10001', 'Invalid credential accepted');
    }
    foreach (['low', 'missing', 'group'] as $case) {
        $db = new ExportSecurityDB();
        if ($case === 'low') { $db->account['user_level'] = 7; }
        if ($case === 'missing') { $db->account = null; }
        if ($case === 'group') { $db->account['user_group'] = ''; }
        exportExpect((runExportAction($action, $db, ['list_id' => '123'])['code'] ?? '') === '10001', 'Invalid account accepted');
    }
    foreach (['456', '1 OR 1=1', ['123']] as $id) {
        $db = new ExportSecurityDB();
        exportExpect(runExportAction($action, $db, ['list_id' => $id])['result'] !== 'success', 'Foreign or invalid list accepted');
    }
    $db = new ExportSecurityDB();
    exportExpect(runExportAction($action, $db, ['list_id' => '123'])['result'] === 'success', 'Authorized export rejected');
    exportExpect($db->queries[1] === ['vicidial_lists', ['list_id' => '123', 'user_group' => 'SALES']], 'Account group not enforced');
    $db = new ExportSecurityDB(); $db->account['pass_hash'] = password_hash('secret', PASSWORD_BCRYPT);
    exportExpect(runExportAction($action, $db, ['list_id' => '123'], 'secret', 1, ['pass_hash_enabled' => 1])['result'] === 'success', 'Bcrypt rejected');
}
$db = new ExportSecurityDB();
exportExpect(runExportAction('goListExport', $db, ['list_id' => '123', 'limit' => '1 UNION SELECT 1', 'offset' => '0'])['result'] !== 'success', 'SQL pagination injection accepted');
echo "List export issue #10091 security tests passed\n";
