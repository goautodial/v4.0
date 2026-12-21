<?php
// Run with: php tests/EmergencyLogoutAuthorizationSecurityTest.php
// Security issue reported by Muhammad Subhan.
declare(strict_types=1);

function emergencyAssert($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
class EmergencyTestDb {
    public $conditions = [];
    public $actor;
    public $targetGroup = 'SALES';
    public $permission = 'U';
    public $writes = 0;
    public function where($key, $value, ...$rest) { $this->conditions[$key] = $value; return $this; }
    public function getOne($table, $columns = null) {
        $where = $this->conditions; $this->conditions = [];
        if ($table === 'vicidial_users') {
            if (($where['user'] ?? '') === 'admin') { return $this->actor; }
            return ($where['user_group'] ?? '') === $this->targetGroup && ($where['user'] ?? '') === 'agent' ? ['user' => 'agent'] : null;
        }
        if ($table === 'user_access_group') { return ['permissions' => json_encode(['user' => ['user_update' => $this->permission]])]; }
        if ($table === 'go_agent_sessions') { return null; }
        throw new RuntimeException('Unexpected query ' . $table);
    }
    public function get($table, ...$args) { $this->conditions = []; return []; }
    public function escape($value) { return $value; }
}
function emergencyApiCase($changes = []) {
    $astDB = new EmergencyTestDb(); $goDB = new EmergencyTestDb();
    $astDB->actor = ['user' => 'admin', 'user_group' => 'SALES', 'user_level' => 9, 'active' => 'Y'];
    $goDB->permission = $changes['permission'] ?? 'U';
    $astDB->targetGroup = $changes['targetGroup'] ?? 'SALES';
    if (isset($changes['level'])) { $astDB->actor['user_level'] = $changes['level']; }
    $goUser = 'admin'; $goPass = 'secret'; $check_result = $changes['authenticated'] ?? 1;
    $log_user = 'forged'; $log_group = 'ADMIN'; $log_ip = 'forged';
    $_SERVER['REQUEST_METHOD'] = $changes['method'] ?? 'POST';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_POST = ['goUserAgent' => 'agent']; $_REQUEST = $_POST;
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goDashboard/goEmergencyLogout.php');
    $source = preg_replace('~include_once\s*\(__DIR__\s*\.\s*"/goAPI\.php"\s*\);~', '', $source, 1, $count);
    emergencyAssert($count === 1, 'Could not isolate dispatcher');
    eval('?>' . $source);
    return [$apiresults, $log_user, $log_group, $log_ip];
}
$tests = [
    'unauthenticated' => [['authenticated' => 0], false],
    'GET' => [['method' => 'GET'], false],
    'non-admin' => [['level' => 8], false],
    'missing permission' => [['permission' => 'N'], false],
    'cross-group target' => [['targetGroup' => 'OTHER'], false],
    'authorized same group' => [[], true],
];
foreach ($tests as $name => [$changes, $allowed]) {
    [$result, $user, $group, $ip] = emergencyApiCase($changes);
    emergencyAssert($allowed ? str_contains($result['result'], 'not logged in') : $result['result'] === 'error', $name . ' returned unexpected result');
    if ($allowed) { emergencyAssert($user === 'admin' && $group === 'SALES' && $ip === '127.0.0.1', 'Actor or audit scope was forged'); }
    echo "PASS $name\n";
}

foreach (['php/EmergencyLogout.php', 'php/dashboard/API_EmergencyLogout.php'] as $endpoint) {
    $path = realpath(__DIR__ . '/../' . $endpoint);
    $code = '$_SERVER["REQUEST_METHOD"]="POST"; $_POST=["goUserAgent"=>"agent","log_user"=>"admin"]; register_shutdown_function(function(){fwrite(STDERR,"STATUS=".http_response_code());}); include ' . var_export($path, true) . ';';
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    emergencyAssert(is_resource($process), 'Could not start endpoint');
    stream_get_contents($pipes[1]); fclose($pipes[1]); $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    emergencyAssert($exit === 0 && str_contains($errors, 'STATUS=401'), $endpoint . ' did not reject anonymous request: ' . $errors);
    echo "PASS anonymous $endpoint\n";
}
