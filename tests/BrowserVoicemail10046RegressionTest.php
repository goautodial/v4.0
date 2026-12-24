<?php
// Run with: php tests/BrowserVoicemail10046RegressionTest.php
declare(strict_types=1);

function browserVoicemailRequest(string $target, array $session, array $post, string $method = 'POST', ?string $permission = null): array
{
    $config = base64_encode(json_encode([$target, $session, $post, $method, $permission]));
    $root = realpath(__DIR__ . '/..');
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class UIHandler {
        public static function getInstance() { return new self(); }
        public function __call($name, $args) { return ''; }
    }
    class LanguageHandler {
        public static function getInstance() { return new self(); }
        public function translateText($key) { echo $key; }
        public function translationFor($key) { return $key; }
    }
    class CreamyUser {
        public static function currentUser() { return new self(); }
        public function __call($name, $args) { return ''; }
    }
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function goGetPermissions($type) { $GLOBALS['permissionTypes'][] = $type; return (object) ['voicemail_update' => $GLOBALS['permission']]; }
        public function API_editVoicemail($fields) { $GLOBALS['calls'][] = $fields; return (object) ['result' => 'success']; }
        public function API_getEditSettingsVoicemailPageData($id) {
            $GLOBALS['pageCalls'][] = $id;
            return [
                'voicemail' => (object) ['result' => 'success', 'data' => (object) [
                    'voicemail_id' => $id, 'password' => 'stored-secret', 'fullname' => 'Alice',
                    'email' => 'alice@example.test', 'active' => 'Y', 'delete_vm_after_email' => 'N',
                    'voicemail_greeting' => null, 'messages' => 0, 'old_messages' => 0,
                ]],
                'voicefiles' => (object) ['file_name' => []],
                'system_setting' => (object) ['data' => (object) ['allow_voicemail_greeting' => false]],
            ];
        }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    [$target, $_SESSION, $_POST, $_SERVER['REQUEST_METHOD'], $GLOBALS['permission']] = json_decode(base64_decode(CONFIG), true);
    $GLOBALS['calls'] = []; $GLOBALS['pageCalls'] = []; $GLOBALS['permissionTypes'] = [];
    require ROOT . '/php/VoicemailUpdateAuthorization.php';
    ob_start();
    register_shutdown_function(function () {
        $body = ob_get_contents();
        ob_end_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'body' => $body, 'calls' => $GLOBALS['calls'], 'pageCalls' => $GLOBALS['pageCalls'], 'permissions' => $GLOBALS['permissionTypes'], 'session' => $_SESSION]);
    });
    $file = ROOT . ($target === 'page' ? '/editsettingsvoicemail.php' : '/php/ModifySettingsVoicemail.php');
    $source = file_get_contents($file);
    // Isolate the browser code from the database/session infrastructure, retaining the real authorization helper.
    $source = preg_replace('~(?:require_once|include_once|include)\s*(?:\(\s*)?(?:__DIR__\s*\.\s*)?[\x27\x22][^\x27\x22]+[\x27\x22]\s*\)?\s*(?:;|(?=\?>))~', '', $source);
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['CONFIG', 'ROOT'], [var_export($config, true), var_export($root, true)], $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start fixture'); }
    $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    $result = json_decode($output, true);
    if ($exit !== 0 || !is_array($result)) { throw new RuntimeException('Fixture failed: ' . $errors . ' ' . $output); }
    return $result;
}
function browserVoicemailAssert(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

$admin = ['username' => 'admin', 'userid' => 1, 'user' => 'admin', 'userrole' => 0, 'usergroup' => 'ADMIN', 'issue10046_csrf' => 'session-token'];
$nonadmin = array_merge($admin, ['userrole' => 2]);
$post = ['modifyid' => '123', 'password' => '', 'fullname' => 'Alice', 'email' => 'alice@example.test', 'csrf_token' => 'session-token'];
foreach ([
    'anonymous' => [[], $post, 'POST', null, 401],
    'partial session' => [array_diff_key($admin, ['user' => true]), $post, 'POST', null, 401],
    'nonadmin without permission' => [$nonadmin, $post, 'POST', 'N', 403],
    'GET' => [$admin, $post, 'GET', null, 405],
    'missing CSRF' => [$admin, array_diff_key($post, ['csrf_token' => true]), 'POST', null, 403],
    'wrong CSRF' => [$admin, array_merge($post, ['csrf_token' => 'wrong']), 'POST', null, 403],
    'array CSRF' => [$admin, array_merge($post, ['csrf_token' => ['session-token']]), 'POST', null, 403],
    'missing session CSRF' => [array_diff_key($admin, ['issue10046_csrf' => true]), $post, 'POST', null, 403],
] as $name => [$session, $data, $method, $permission, $status]) {
    $result = browserVoicemailRequest('update', $session, $data, $method, $permission);
    browserVoicemailAssert($result['status'] === $status && $result['calls'] === [], $name . ': ' . json_encode($result));
}
foreach ([[$admin, null, ''], [$nonadmin, 'U', '4321']] as [$session, $permission, $pin]) {
    $result = browserVoicemailRequest('update', $session, array_merge($post, ['password' => $pin]), 'POST', $permission);
    browserVoicemailAssert($result['status'] === 200 && $result['body'] === '1' && count($result['calls']) === 1 && $result['calls'][0]['pass'] === $pin, 'authorized update: ' . json_encode($result));
}
foreach ([[], $nonadmin] as $session) {
    $result = browserVoicemailRequest('page', $session, ['vmid' => '123'], 'POST', 'N');
    browserVoicemailAssert($result['status'] >= 400 && $result['pageCalls'] === [], 'unauthorized page: ' . json_encode($result));
}
$result = browserVoicemailRequest('page', array_diff_key($admin, ['issue10046_csrf' => true]), ['vmid' => '123']);
$body = $result['body'];
$token = $result['session']['issue10046_csrf'] ?? '';
browserVoicemailAssert($result['status'] === 200 && $result['pageCalls'] === ['123'], 'authorized page not loaded');
browserVoicemailAssert((bool) preg_match('/^[a-f0-9]{64}$/', $token) && strpos($body, 'name="csrf_token" value="' . $token . '"') !== false, 'form CSRF token missing');
browserVoicemailAssert(strpos($body, 'stored-secret') === false && (bool) preg_match('/<input\b[^>]*type="password"[^>]*name="password"[^>]*>/i', $body, $match) && !preg_match('/\bvalue\s*=/i', $match[0]), 'PIN must be empty and write-only');
browserVoicemailAssert(strpos($body, '$("#modifyform").validate(') !== false && strpos($body, '$.post("./php/ModifySettingsVoicemail.php"') !== false && strpos($body, '$("#modifyform").serialize()') !== false, 'form submission wiring missing');
echo "Browser voicemail issue 10046 regression tests passed\n";
