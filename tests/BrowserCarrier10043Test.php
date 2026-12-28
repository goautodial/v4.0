<?php
// Run with: php tests/BrowserCarrier10043Test.php
declare(strict_types=1);

function carrierRequest(string $target, array $session, array $post, array $permission): array
{
    $config = base64_encode(json_encode([$target, $session, $post, $permission]));
    $root = realpath(__DIR__ . '/..');
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class UIHandler { public static function getInstance() { return new self(); } }
    class LanguageHandler { public static function getInstance() { return new self(); } }
    class CreamyUser { public static function currentUser() { return new self(); } }
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function goGetPermissions($type) { $GLOBALS['permissionType'] = $type; return (object) $GLOBALS['permission']; }
        public function API_getSettingsCarriersPageData() { $GLOBALS['calls'][] = 'list'; throw new \RuntimeException('loaded'); }
        public function API_getEditSettingsCarrierPageData($id) { $GLOBALS['calls'][] = $id; throw new \RuntimeException('loaded'); }
        public function API_getCarrierInfo($id) { $GLOBALS['calls'][] = $id; return (object) ['result' => 'success']; }
    }
}
namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    [$target, $_SESSION, $_POST, $GLOBALS['permission']] = json_decode(base64_decode(CONFIG), true);
    $GLOBALS['calls'] = []; $GLOBALS['permissionType'] = null;
    ob_start();
    register_shutdown_function(function () {
        $body = ob_get_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'body' => $body, 'calls' => $GLOBALS['calls'], 'permissionType' => $GLOBALS['permissionType']]);
    });
    $paths = ['list' => '/settingscarriers.php', 'edit' => '/editsettingscarrier.php', 'proxy' => '/php/ViewCarrier.php'];
    $source = file_get_contents(ROOT . $paths[$target]);
    $source = preg_replace('~(?:require_once|include_once|include)\s*(?:\(\s*)?(?:__DIR__\s*\.\s*)?[\x27\x22][^\x27\x22]+[\x27\x22]\s*\)?\s*(?:;|(?=\?>))~', '', $source);
    try { eval('?>' . $source); } catch (\RuntimeException $e) { if ($e->getMessage() !== 'loaded') { throw $e; } }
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
function carrierAssert(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
$session = ['username' => 'alice', 'userid' => 1, 'user' => 'alice', 'usergroup' => 'TENANT', 'userrole' => 2];
$read = ['carriers_read' => 'R', 'carriers_update' => 'N'];
$update = ['carriers_read' => 'R', 'carriers_update' => 'U'];
foreach (['list', 'edit', 'proxy'] as $target) {
    $post = ['cid' => 'carrier1', 'carrier_id' => 'carrier1'];
    foreach ([[[], $update, 401], [$session, [], 403]] as [$s, $p, $status]) {
        $result = carrierRequest($target, $s, $post, $p);
        carrierAssert($result['status'] === $status && $result['calls'] === [], "$target denied: " . json_encode($result));
    }
    $result = carrierRequest($target, $session, $post, $target === 'edit' ? $update : $read);
    carrierAssert($result['status'] === 200 && $result['calls'] === [$target === 'list' ? 'list' : 'carrier1'] && $result['permissionType'] === 'carriers', "$target authorized: " . json_encode($result));
}
$result = carrierRequest('edit', $session, ['cid' => 'carrier1'], $read);
carrierAssert($result['status'] === 403 && $result['calls'] === [], 'edit requires update permission');
foreach (['edit', 'proxy'] as $target) {
    $result = carrierRequest($target, $session, [$target === 'edit' ? 'cid' : 'carrier_id' => ['bad']], $update);
    carrierAssert($result['status'] === 400 && $result['calls'] === [], "$target rejects invalid ID");
}
$source = file_get_contents(__DIR__ . '/../settingscarriers.php');
carrierAssert(strpos($source, '$carriers = $pageData[\'carriers\'];') !== false && strpos($source, '$carriers->carrier_id[$i]') !== false, 'selector must use scoped page data');
echo "Browser carrier issue 10043 tests passed\n";
