<?php
// Run with: php tests/GoogleSheetIssue10058Test.php

declare(strict_types=1);

function runSheetEndpoint(string $endpoint, array $session, array $post, string $method = 'POST', $permission = 'U', string $result = 'success'): array
{
    $config = base64_encode(json_encode([$session, $post, $method, $permission, $result]));
    $file = realpath(__DIR__ . '/../php/' . $endpoint . '.php');
    $defaults = realpath(__DIR__ . '/../php/CRMDefaults.php');
    $code = <<<'PHP'
namespace creamy {
    class SessionHandler { public function __construct() {} }
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function goGetPermissions($type) {
            if ($GLOBALS['permission'] === 'throw') { throw new \RuntimeException('unavailable'); }
            return (object) ['campaign_update' => $GLOBALS['permission']];
        }
        public function API_updateCampaignGoogleSheet($fields) {
            $GLOBALS['calls'][] = $fields;
            return (object) ['result' => $GLOBALS['result']];
        }
    }
}
namespace {
    require DEFAULTS;
    [$_SESSION, $_POST, $_SERVER['REQUEST_METHOD'], $GLOBALS['permission'], $GLOBALS['result']] = json_decode(base64_decode(CONFIG), true);
    $GLOBALS['calls'] = [];
    register_shutdown_function(function () {
        fwrite(STDERR, 'SHEET_TEST=' . json_encode(['status' => http_response_code() ?: 200, 'calls' => $GLOBALS['calls']]));
    });
    $source = file_get_contents(ENDPOINT);
    $source = preg_replace('~require_once\s*\(\s*__DIR__\s*\.\s*[\x27\x22]/[^\x27\x22]+[\x27\x22]\s*\)\s*;~', '', $source);
    eval('?>' . $source);
}
PHP;
    $code = str_replace(['DEFAULTS', 'CONFIG', 'ENDPOINT'], [var_export($defaults, true), var_export($config, true), var_export($file, true)], $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start fixture'); }
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || !preg_match('/SHEET_TEST=(\{.*\})/', $errors, $match)) { throw new RuntimeException($errors); }
    return [json_decode($match[1], true), $body];
}

$admin = ['username' => 'admin', 'userid' => 1, 'userrole' => 0, 'usergroup' => 'group', 'issue10058_csrf' => 'token'];
$manager = array_merge($admin, ['userrole' => 1]);
$post = ['csrf_token' => 'token', 'campaign_id' => 'C1', 'old_google_sheet_ids' => 'one two', 'google_sheet_id' => 'three', 'google_sheet_ids' => 'one two three', 'selected_sheet_id' => 'two'];
$count = 0;
foreach (['AddGoogleSheet' => 'one two three', 'DeleteGoogleSheet' => 'one three'] as $endpoint => $expected) {
    foreach ([
        [[], $post, 'POST', 'U', 401],
        [array_diff_key($admin, ['userid' => true]), $post, 'POST', 'U', 401],
        [$admin, $post, 'GET', 'U', 405],
        [$admin, array_diff_key($post, ['csrf_token' => true]), 'POST', 'U', 403],
        [$admin, array_merge($post, ['csrf_token' => ['token']]), 'POST', 'U', 403],
        [$admin, array_merge($post, ['csrf_token' => 'wrong']), 'POST', 'U', 403],
        [array_merge($admin, ['issue10058_csrf' => '']), $post, 'POST', 'U', 403],
        [$manager, $post, 'POST', 'N', 403],
        [$manager, $post, 'POST', null, 403],
        [$manager, $post, 'POST', 'throw', 403],
        [array_diff_key($manager, ['userrole' => true]), $post, 'POST', 'U', 403],
        [array_diff_key($manager, ['usergroup' => true]), $post, 'POST', 'U', 403],
    ] as [$session, $data, $method, $permission, $status]) {
        [$actual, $body] = runSheetEndpoint($endpoint, $session, $data, $method, $permission);
        if ($actual['status'] !== $status || $actual['calls'] !== [] || $body !== '0') { throw new RuntimeException($endpoint . ' denial: ' . json_encode([$actual, $body])); }
        $count++;
    }
    foreach ([$admin, $manager] as $session) {
        foreach (['success' => '1', 'error' => '0'] as $result => $bodyExpected) {
            [$actual, $body] = runSheetEndpoint($endpoint, $session, $post, 'POST', 'U', $result);
            $fields = ['goAction' => 'goUpdateCampaignGoogleSheet', 'campaign_id' => 'C1', 'google_sheet_ids' => $expected];
            if ($actual['status'] !== 200 || $actual['calls'] !== [$fields] || $body !== $bodyExpected) { throw new RuntimeException($endpoint . ' allowed: ' . json_encode([$actual, $body])); }
            $count++;
        }
    }
}
$page = file_get_contents(__DIR__ . '/../edittelephonycampaign.php');
if (substr_count($page, "csrf_token: <?= json_encode(\$_SESSION['issue10058_csrf']") !== 2 || strpos($page, 'random_bytes(32)') === false) { throw new RuntimeException('Browser token integration missing'); }
echo "$count endpoint cases and browser integration passed\n";
