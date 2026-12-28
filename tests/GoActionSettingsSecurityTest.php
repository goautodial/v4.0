<?php
// Run with: php tests/GoActionSettingsSecurityTest.php
function expectSettings($condition, $message) { if (!$condition) throw new RuntimeException($message); }
class SettingsTestDB {
    public $actor = ['user' => 'admin', 'user_group' => 'ADMIN', 'user_level' => 9, 'active' => 'Y'];
    public $existing = ['value' => '5'], $writes = [], $conditions = [], $fail = '', $error = '', $tenants = [], $tenantConditions = null;
    public function where($key, $value) { $this->conditions[$key] = $value; return $this; }
    public function getOne($table, $columns = '*') {
        $this->conditions = [];
        if ($table === 'vicidial_users') return $this->actor;
        if ($this->fail === 'read') { $this->error = 'database error'; return null; }
        return $this->existing;
    }
    public function get($table, $limit = null, $columns = '*') {
        expectSettings($table === 'go_multi_tenant' && $limit === 1 && $columns === 'tenant_id', 'Unexpected tenant lookup');
        $this->tenantConditions = $this->conditions; $this->conditions = [];
        if ($this->fail === 'tenant_exception') throw new RuntimeException('tenant lookup failed');
        if ($this->fail === 'tenant_error') $this->error = 'tenant lookup failed';
        if ($this->fail === 'tenant_invalid') return false;
        return $this->tenants;
    }
    public function getLastError() { return $this->error; }
    public function insert($table, $data) {
        $this->writes[] = [$table, $data];
        return $this->fail === ($table === 'settings' ? 'save' : 'audit') ? false : 1;
    }
    public function update($table, $data) {
        $this->writes[] = [$table, $data];
        return $this->fail !== 'save';
    }
}
function runSettings($post, $options = []) {
    $astDB = new SettingsTestDB(); $goDB = new SettingsTestDB();
    $astDB->actor = array_merge($astDB->actor, $options['actor'] ?? []);
    $goDB->existing = array_key_exists('existing', $options) ? $options['existing'] : ['value' => '5'];
    $goDB->fail = $options['fail'] ?? '';
    $goDB->tenants = $options['tenants'] ?? [];
    $goUser = 'admin'; $check_result = $options['auth'] ?? 1;
    $_SERVER['REQUEST_METHOD'] = $options['method'] ?? 'POST';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    $_POST = $post; $_REQUEST = array_merge($post, ['log_user' => 'spoof', 'log_ip' => 'spoof']);
    include __DIR__ . '/../goAPIv2/goSettings/goActionSettings.php';
    return [$apiresults, $goDB->writes, $goDB->tenantConditions];
}
foreach ([['auth' => 0], ['method' => 'GET'], ['actor' => ['user' => 'other']], ['actor' => ['active' => 'N']], ['actor' => ['user_level' => 8]], ['actor' => ['user_group' => 'OTHER']]] as $options) {
    [$result, $writes] = runSettings(['seats' => '5'], $options);
    expectSettings($result['result'] === 'error' && !$writes, 'Unauthorized request wrote settings');
}
foreach ([['tenants' => [['tenant_id' => 'ADMIN']]], ['fail' => 'tenant_error'], ['fail' => 'tenant_exception'], ['fail' => 'tenant_invalid']] as $options) {
    [$result, $writes, $conditions] = runSettings(['seats' => '5'], $options);
    expectSettings($result['result'] === 'error' && !$writes && $conditions === ['tenant_id' => 'ADMIN'], 'Tenant or failed lookup was authorized');
}
foreach ([[], ['seats' => ''], ['seats' => '-1'], ['seats' => '1.0'], ['seats' => '1e2'], ['seats' => ' 1'], ['seats' => '01'], ['seats' => []], ['seats' => '999999999999999999999999'], ['seats' => '0'], ['seats' => '0', 'confirm_unlimited' => 'yes']] as $post) {
    [$result, $writes] = runSettings($post);
    expectSettings($result['result'] === 'error' && !$writes, 'Invalid seats accepted');
}
foreach ([['seats' => '5'], ['seats' => '0', 'confirm_unlimited' => '1']] as $post) {
    foreach ([['existing' => null], []] as $options) {
        [$result, $writes, $conditions] = runSettings($post, $options);
        expectSettings($result['result'] === 'success' && count($writes) === 2 && $conditions === ['tenant_id' => 'ADMIN'], 'Valid non-tenant create or update failed');
        $audit = $writes[1][1];
        expectSettings($writes[1][0] === 'go_action_logs' && $audit['user'] === 'admin' && $audit['user_group'] === 'ADMIN' && $audit['ip_address'] === '192.0.2.1' && $audit['db_query'] === '', 'Audit identity or contents invalid');
    }
}
foreach (['read', 'save', 'audit'] as $fail) {
    [$result, $writes] = runSettings(['seats' => '5'], ['fail' => $fail]);
    expectSettings($result['result'] === 'error' && (strpos($result['msg'], 'were saved') !== false) === ($fail === 'audit'), 'Failure was misreported');
}
echo "Seat settings security tests passed\n";
