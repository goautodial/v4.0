<?php
// Run with: php tests/GoCallbackOwnershipIssue10058Test.php
function callbackAssert($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
function get_settings($type, $db, ...$args) {
    return $type === 'user' ? (object) ['user' => $args[0], 'user_id' => 7] : (object) ['agentonly_callback_campaign_lock' => $db->lock];
}
function check_agent_login($db, $user) { return $db->loggedIn; }
class CallbackDB {
    public $conditions = [], $writes = [], $count = 0, $loggedIn = true, $lock = 1, $owner = 'alice', $recipient = 'USERONLY', $campaign = 'C1', $failUpdate = false;
    public function where($key, $value, $operator = '=') { $this->conditions[] = [$key, $value, $operator]; }
    public function getOne($table, $columns) {
        $conditions = $this->conditions; $this->conditions = [];
        if ($table === 'vicidial_live_agents') { return ['campaign_id' => 'C1']; }
        if ($table === 'vicidial_list') { return ['phone_number' => '123']; }
        if ($table === 'vicidial_callbacks') {
            if (!in_array(['user', $this->owner, '='], $conditions, true) || !in_array(['recipient', $this->recipient, '='], $conditions, true) ||
                ($this->lock > 0 && !in_array(['campaign_id', $this->campaign, '='], $conditions, true))) { return null; }
            return ['lead_id' => 42];
        }
        throw new RuntimeException('Unexpected table ' . $table);
    }
    public function update($table, $data) { $this->writes[] = [$table, $data, $this->conditions]; $this->conditions = []; $this->count = $this->failUpdate ? 0 : 1; return !$this->failUpdate; }
    public function getRowCount() { return $this->count; }
    public function insert($table, $data) { $this->writes[] = [$table, $data]; return 1; }
}
function runCallback($action, $options = []) {
    $_GET = []; $_POST = $options['input'] ?? ['goCallbackID' => '1'];
    $goUser = 'alice'; $auth = $options['auth'] ?? 1; $allowedAPIAccess = $options['access'] ?? 1;
    $astDB = new CallbackDB(); $goDB = new CallbackDB();
    foreach (['owner', 'recipient', 'campaign', 'lock', 'loggedIn', 'failUpdate'] as $key) { if (array_key_exists($key, $options)) { $astDB->$key = $options[$key]; } }
    include __DIR__ . '/../goAPIv2/goAgent/' . $action . '.php';
    return [$APIResult, $astDB, $goDB];
}
$tests = 0;
foreach (['goCallbackResched', 'goCallbackSkip'] as $action) {
    foreach ([['auth' => 0], ['access' => 0], ['loggedIn' => false], ['owner' => 'bob'], ['recipient' => 'ANYONE'], ['campaign' => 'C2'], ['lock' => null], ['input' => []], ['input' => ['goCallbackID' => ['1']]], ['failUpdate' => true]] as $options) {
        [$result, $ast, $go] = runCallback($action, $options);
        callbackAssert($result['result'] === 'error', "$action should reject " . json_encode($options));
        callbackAssert(!$go->writes, 'Denied request must not write secondary records');
        if (empty($options['failUpdate'])) { callbackAssert(!$ast->writes, 'Denied request must not write callbacks'); }
        $tests++;
    }
    [$result, $ast, $go] = runCallback($action, ['input' => ['goCallbackID' => '1', 'goUserID' => 'bob', 'goCallbackOnly' => '0']]);
    callbackAssert($result['result'] === 'success', "$action should succeed for owner");
    $write = $ast->writes[0];
    foreach ([['callback_id', '1', '='], ['user', 'alice', '='], ['recipient', 'USERONLY', '='], ['campaign_id', 'C1', '='], ['status', ['INACTIVE', 'DEAD'], 'NOT IN']] as $condition) {
        callbackAssert(in_array($condition, $write[2], true), 'Missing write condition ' . json_encode($condition));
    }
    callbackAssert(!isset($write[1]['user']) && !isset($write[1]['recipient']), 'Must not change callback owner or recipient');
    $tests++;
    [$result] = runCallback($action, ['lock' => 0, 'campaign' => 'C2']);
    callbackAssert($result['result'] === 'success', 'Unlocked callbacks may belong to another campaign'); $tests++;
}
echo "$tests callback ownership tests passed\n";
