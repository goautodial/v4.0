<?php
// Run with: php tests/VoicemailGroupPermissionSchemaTest.php
// Isolates the group editor from its API transport; exercises its actual serialization.
namespace creamy {
    class APIHandler {
        public static $fields;
        public static function getInstance() { return new self(); }
        public function API_editUserGroup($fields) { self::$fields = $fields; return (object) ['result' => 'success']; }
    }
}
namespace {
    require_once __DIR__ . '/../goAPIv2/goVoicemails/voicemailAuthorization.php';

    class PermissionFixtureDB {
        private $row;
        public function __construct($row) { $this->row = $row; }
        public function where($key, $value) { return $this; }
        public function getOne($table, $columns) { return $this->row; }
    }
    function savedPermissions(array $post): array {
        $_POST = $post + ['modifyid' => 'TENANT_A'];
        $_REQUEST = $_POST;
        \creamy\APIHandler::$fields = null;
        $source = file_get_contents(__DIR__ . '/../php/ModifyUsergroup.php');
        $source = preg_replace("~require_once\\s*\\(__DIR__\\s*\\.\\s*'/APIHandler.php'\\);~", '', $source);
        ob_start();
        try { eval('?>' . $source); } finally { ob_end_clean(); }
        $fields = \creamy\APIHandler::$fields;
        if (!is_array($fields)) { throw new \RuntimeException('Group editor did not call API'); }
        $decoded = json_decode($fields['permissions'], true);
        if (!is_array($decoded)) { throw new \RuntimeException('Group editor produced invalid JSON'); }
        return $decoded;
    }
    function authorized($permissions, string $permission) {
        $ast = new PermissionFixtureDB(['user' => 'manager', 'user_level' => '9', 'active' => 'Y', 'user_group' => 'TENANT_A']);
        $go = new PermissionFixtureDB($permissions === null ? null : ['permissions' => $permissions]);
        return voicemailAuthorizedGroup($ast, $go, 'manager', 1, $permission);
    }
    $failures = [];
    $check = function ($condition, $message) use (&$failures) { if (!$condition) { $failures[] = $message; } };
    $rights = ['voicemail_create' => 'C', 'voicemail_read' => 'R', 'voicemail_update' => 'U', 'voicemail_delete' => 'D'];

    // Each checkbox must survive serialization independently; unchecked rights must deny.
    foreach ($rights as $enabled => $value) {
        $saved = savedPermissions([$enabled => 'on']);
        foreach ($rights as $name => $code) {
            $expected = $name === $enabled ? $code : 'N';
            $check(($saved['voicemail'][$name] ?? null) === $expected, "save $enabled: expected $name=$expected");
            $actual = authorized(json_encode($saved), $name);
            $check($actual === ($name === $enabled ? 'TENANT_A' : false), "saved $enabled: incorrect authorization for $name");
        }
    }
    $saved = savedPermissions(['voicemail_permissions_present' => '1']);
    foreach ($rights as $name => $code) {
        $check(($saved['voicemail'][$name] ?? null) === 'N', "unchecked $name must persist as N");
    }
    foreach ([null, '', '{', '{}', '{"voicemail":null}', '{"voicemail":{}}', '{"voicemail":{"voicemail_update":"R"}}'] as $raw) {
        foreach ($rights as $name => $code) {
            $check(authorized($raw, $name) === false, "missing/invalid permissions must deny $name: " . var_export($raw, true));
        }
    }
    foreach ($rights as $name => $code) {
        $raw = json_encode(['voicemail' => [$name => $code]]);
        foreach ($rights as $other => $unused) {
            $check(authorized($raw, $other) === ($name === $other ? 'TENANT_A' : false), "$name must grant only itself, checked $other");
        }
    }
    $check(authorized(json_encode(['voicemail' => ['unknown' => 'U']]), 'unknown') === false, 'unknown permission must be denied');
    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\n");
        exit(1);
    }
    echo "Voicemail group permission schema tests passed\n";
}
