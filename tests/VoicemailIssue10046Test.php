<?php
// Run with: php tests/VoicemailIssue10046Test.php
require_once __DIR__ . '/../goAPIv2/goVoicemails/voicemailAuthorization.php';
function vmAssert($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function log_action(...$args) { $GLOBALS['vmLogs'][] = $args; }
function rebuildconfQuery($db) {}
class VmTestDb {
    public $count = 0, $conditions = [], $writes = [], $lookups = [], $user, $rows, $updateResult = true;
    function __construct($user, $rows) { $this->user = $user; $this->rows = $rows; }
    function escape($value) { return $value; }
    function where($key, $value, $op = '=') { $this->conditions[] = [$key, $value]; }
    function orderBy(...$args) {}
    function getOne($table, $columns = null) {
        $conditions = $this->conditions; $this->conditions = []; $this->lookups[] = [$table, $conditions];
        if ($table === 'vicidial_users') return $this->user;
        foreach ($this->rows as $row) {
            $match = true;
            foreach ($conditions as [$key, $value]) {
                if ($key === '(user_group = ? OR user_group = ?)') $match = $match && in_array($row['user_group'], $value, true);
                elseif ($key === 'voicemail_id' || $key === 'user_group') $match = $match && $row[$key] === $value;
                else throw new RuntimeException('Unexpected condition ' . $key);
            }
            if ($match) { $this->count = 1; return $row; }
        }
        $this->count = 0; return null;
    }
    function update($table, $data) { $this->writes[] = [$table, $data, $this->conditions]; $this->conditions = []; return $this->updateResult; }
}
class VmAccessDb {
    public $permissions;
    function __construct($permissions) { $this->permissions = $permissions; }
    function where($key, $value) {}
    function getOne($table, $columns) { return ['permissions' => json_encode($this->permissions)]; }
}
function runVm($action, $user, $request, $check = 1, $permissions = ['voicemail' => ['voicemail_read' => 'R', 'voicemail_update' => 'U']], $options = []) {
    $rows = [
        ['voicemail_id' => '101', 'user_group' => 'TEAM', 'pass' => 'old-secret', 'fullname' => 'Alice', 'email' => 'a@example.org', 'active' => 'Y'],
        ['voicemail_id' => '102', 'user_group' => 'OTHER', 'pass' => 'foreign-secret'],
        ['voicemail_id' => '103', 'user_group' => '---ALL---', 'pass' => 'shared-secret'],
    ];
    $astDB = new VmTestDb($user, $rows); $goDB = new VmAccessDb($permissions);
    $goUser = 'alice'; $check_result = $check; $session_user = 'spoof'; $log_user = 'spoof'; $log_group = 'OTHER'; $log_ip = '127.0.0.1';
    $astDB->updateResult = $options['updateResult'] ?? true;
    $_SERVER['REQUEST_METHOD'] = $options['method'] ?? 'POST';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    $_GET = $options['get'] ?? [];
    $_POST = $options['post'] ?? ($_SERVER['REQUEST_METHOD'] === 'POST' ? $request : []);
    $_REQUEST = $request; $GLOBALS['vmLogs'] = [];
    $source = file_get_contents(__DIR__ . '/../goAPIv2/goVoicemails/' . $action . '.php');
    $source = str_replace('include_once (__DIR__ . "/goAPI.php");', '', $source, $n);
    vmAssert($n === 1, 'dispatcher isolation failed');
    $source = str_replace("require_once __DIR__ . '/voicemailAuthorization.php';", '', $source);
    eval('?>' . $source);
    return [$apiresults, $astDB, $GLOBALS['vmLogs']];
}
$user = ['user' => 'alice', 'user_level' => '9', 'user_group' => 'TEAM', 'active' => 'Y'];
foreach (['goGetVoicemailInfo', 'goEditVoicemail'] as $action) {
    $req = ['voicemail_id' => '101', 'fullname' => 'Alice', 'email' => 'a@example.org'];
    foreach ([null, array_merge($user, ['user_level' => '8']), array_merge($user, ['active' => 'N']), array_merge($user, ['user_group' => '']), array_merge($user, ['user' => 'spoof'])] as $bad) {
        [$result, $db] = runVm($action, $bad, $req);
        vmAssert($result['result'] !== 'success' && !$db->writes && count($db->lookups) === 1, 'invalid user must be denied');
    }
    [$result, $db] = runVm($action, $user, $req, 0);
    vmAssert($result['result'] !== 'success' && !$db->lookups, 'unauthenticated must be denied');
    [$result, $db] = runVm($action, $user, $req, 1, []);
    vmAssert($result['result'] !== 'success' && !$db->writes && count($db->lookups) === 1, 'missing voicemail permission must deny access');
    foreach (['102' => false, '103' => $action === 'goGetVoicemailInfo'] as $id => $allowed) {
        $req['voicemail_id'] = (string) $id;
        [$result, $db] = runVm($action, $user, $req);
        vmAssert(($result['result'] === 'success') === $allowed, 'foreign/shared scope failed');
    }
}
[$result] = runVm('goGetVoicemailInfo', $user, ['voicemail_id' => '101']);
vmAssert($result['result'] === 'success' && !isset($result['data']['pass']) && strpos(json_encode($result), 'old-secret') === false, 'PIN leaked in info');
foreach (['' => false, 'new-secret' => true] as $pin => $changed) {
    [$result, $db, $logs] = runVm('goEditVoicemail', $user, ['voicemail_id' => '101', 'fullname' => 'Alice', 'email' => 'a@example.org', 'pass' => $pin]);
    vmAssert($result['result'] === 'success' && count($db->writes) === 1, 'edit failed');
    [$table, $data, $conditions] = $db->writes[0];
    vmAssert(isset($data['pass']) === $changed && (!$changed || $data['pass'] === $pin), 'blank PIN must remain unchanged');
    vmAssert($conditions === [['user_group', 'TEAM'], ['voicemail_id', '101']], 'update must be scoped');
    vmAssert(strpos(json_encode([$result, $logs]), 'secret') === false && count($logs[0]) === 6 && $logs[0][2] === 'alice' && $logs[0][3] === '192.0.2.10' && $logs[0][5] === 'TEAM', 'audit or result leaked PIN or spoofed identity');
}
$req = ['voicemail_id' => '101', 'fullname' => 'Alice', 'email' => 'a@example.org', 'pass' => 'new-secret'];
foreach ([['method' => 'GET', 'get' => ['pass' => 'new-secret']], ['get' => ['pass' => 'new-secret']], ['method' => 'POST', 'post' => []]] as $options) {
    [$result, $db, $logs] = runVm('goEditVoicemail', $user, $req, 1, ['voicemail' => ['voicemail_update' => 'U']], $options);
    vmAssert($result['result'] !== 'success' && !$db->writes && !$logs, 'query-string or non-POST PIN must be denied');
}
[$result, $db, $logs] = runVm('goEditVoicemail', $user, $req, 1, ['voicemail' => ['voicemail_update' => 'U']], ['updateResult' => false]);
vmAssert($result['result'] !== 'success' && count($db->writes) === 1 && !$logs, 'failed update must not be audited as successful');
[$result, $db, $logs] = runVm('goEditVoicemail', array_merge($user, ['user_group' => '---ALL---']), array_merge($req, ['voicemail_id' => '103']));
vmAssert($result['result'] !== 'success' && !$db->writes && !$logs, 'shared group must not authorize shared mailbox writes');
echo "Issue #10046 voicemail tests passed.\n";
