<?php
// Run with: php tests/BulkUploadAuthorizationSecurityTest.php
function uploadExpect($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
class BulkUploadAuthDB {
    public $account = ['user' => 'api', 'user_level' => 9, 'user_group' => 'SALES', 'pass' => 'secret', 'pass_hash' => ''];
    public $conditions = [];
    public $lookups = [];
    public function where($column, $value) { $this->conditions[$column] = $value; return $this; }
    public function escape($value) { return $value; }
    public function getOne($table, $columns = null) {
        $conditions = $this->conditions;
        $this->conditions = [];
        $this->lookups[] = [$table, $conditions];
        if ($table === 'vicidial_users') { return $this->account; }
        if ($table === 'vicidial_lists') {
            return ($conditions['list_id'] === '123' && (!isset($conditions['user_group']) || $conditions['user_group'] === 'SALES')) ? ['list_id' => '123'] : null;
        }
        throw new RuntimeException('Unexpected lookup ' . $table);
    }
}
function runBulkAuth($handler, $db, $request, $password = 'secret', $checked = 1, $settings = ['pass_hash_enabled' => 0]) {
    $astDB = $db;
    $goUser = 'api';
    $goPass = $password;
    $check_result = $checked;
    $system_settings = $settings;
    $_REQUEST = $request;
    $path = __DIR__ . '/../goAPIv2/goUploadLeads/' . $handler . '.php';
    if ($handler === 'goUploadMe') {
        $source = file_get_contents($path);
        $source = substr($source, 0, strpos($source, 'function goGetCampaignList'));
        $source = str_replace('__FILE__', var_export(realpath($path), true), $source);
        eval('?>' . $source);
    } else {
        include $path;
    }
    return $apiresults;
}
foreach (['goUploadMe', 'goUploadMeJSON'] as $handler) {
    $request = $handler === 'goUploadMe' ? ['goListId' => '123'] : ['jsonData' => json_encode(['list_id' => '123', 'leads' => [['fields' => [['FieldName' => 'list_id', 'FieldValue' => '456']]]]])];
    foreach ([['', 1], ['wrong', 1], ['secret', 0]] as $credentials) {
        $db = new BulkUploadAuthDB();
        $result = runBulkAuth($handler, $db, $request, $credentials[0], $credentials[1]);
        uploadExpect($result['message'] === 'Upload access denied.', $handler . ' accepted invalid credentials');
    }
    $db = new BulkUploadAuthDB();
    $db->account['user_level'] = 7;
    uploadExpect(runBulkAuth($handler, $db, $request)['message'] === 'Upload access denied.', 'Low privilege accepted');
    $db = new BulkUploadAuthDB();
    $db->account['user_group'] = 'OTHER';
    uploadExpect(runBulkAuth($handler, $db, $request)['message'] === 'List not found or access denied.', 'Foreign list accepted');
    $db = new BulkUploadAuthDB();
    $result = runBulkAuth($handler, $db, $request);
    $expected = $handler === 'goUploadMe' ? 'No upload file was provided.' : 'Lead list ID does not match the selected list.';
    uploadExpect($result['message'] === $expected, 'Authorized check or mismatch failed');
    uploadExpect($db->lookups[1][1] === ['list_id' => '123', 'user_group' => 'SALES'], 'List ownership not bound');
    $db = new BulkUploadAuthDB();
    $db->account['pass_hash'] = password_hash('secret', PASSWORD_BCRYPT);
    uploadExpect(runBulkAuth($handler, $db, $request, 'secret', 1, ['pass_hash_enabled' => 1])['message'] === $expected, 'Valid bcrypt rejected');
    $db = new BulkUploadAuthDB();
    $db->account = null;
    uploadExpect(runBulkAuth($handler, $db, $request)['message'] === 'Upload access denied.', 'Missing account accepted');
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../goAPIv2/goUploadLeads/' . $handler . '.php'));
    uploadExpect($output === 'Direct access denied', 'Direct entry was not blocked');
}
echo "Bulk upload authorization tests passed\n";
