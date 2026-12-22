<?php
// Run with: php tests/ClearApiField10076Test.php
function expectClearField($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
function check_agent_login($db, $user) { return $db->loggedIn; }
class ClearApiFieldDB {
    public $loggedIn = true;
    public $succeed = true;
    public $conditions = [];
    public $writes = [];
    public function where($key, $value) { $this->conditions[] = [$key, $value]; }
    public function update($table, $values) {
        $this->writes[] = [$table, $values, $this->conditions];
        return $this->succeed;
    }
}
function invokeClearField($get, $post, $auth = 1, $loggedIn = true, $succeed = true) {
    $astDB = new ClearApiFieldDB();
    $astDB->loggedIn = $loggedIn;
    $astDB->succeed = $succeed;
    $goUser = 'alice';
    $_GET = $get;
    $_POST = $post;
    include __DIR__ . '/../goAPIv2/goAgent/goClearAPIField.php';
    return [$APIResult, $astDB->writes];
}
foreach ([['goComments' => 'external_transferconf'], []] as $get) {
    $post = $get ? [] : ['goComments' => 'external_transferconf'];
    [$result, $writes] = invokeClearField($get, $post);
    expectClearField($result['result'] === 'success', 'Valid field must succeed');
    expectClearField($writes === [['vicidial_live_agents', ['external_transferconf' => ''], [['user', 'alice']]]], 'Update must use fixed identifier and authenticated owner');
}
foreach ([null, '', 'user', 'external_transferconf`=1, user', ['external_transferconf']] as $field) {
    [$result, $writes] = invokeClearField(['goComments' => $field], []);
    expectClearField($result['result'] === 'error' && !$writes, 'Invalid field must not write');
}
foreach ([[0, true], [1, false]] as [$auth, $loggedIn]) {
    [$result, $writes] = invokeClearField([], ['goComments' => 'external_transferconf'], $auth, $loggedIn);
    expectClearField($result['result'] === 'error' && !$writes, 'Unauthenticated or logged-out agent must not write');
}
[$result] = invokeClearField([], ['goComments' => 'external_transferconf'], 1, true, false);
expectClearField($result['result'] === 'error', 'Update failures must be reported');
echo "Issue #10076 clear field tests passed.\n";
