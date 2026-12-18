<?php
// Run with: php tests/EditContactsXssTest.php

namespace creamy {
    class UIHandler {
        public static function getInstance() { return new self(); }
        public function getVueAvatar($name, $avatar, $size) { return '<avatar username="' . $name . '"></avatar>'; }
        public function __call($name, $arguments) { return ''; }
    }
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function API_getLeadsInfo($id) { return $GLOBALS['fixture']; }
        public function API_getAllDispositions() { return (object) ['status' => [], 'status_name' => []]; }
    }
    class LanguageHandler {
        public static function getInstance() { return new self(); }
        public function __call($name, $arguments) { return ''; }
    }
    class CreamyUser {
        public static function currentUser() { return new self(); }
        public function getUserRole() { return 0; }
        public function getUserId() { return 1; }
        public function getUserName() { return 'test'; }
        public function getUserAvatar() { return ''; }
    }
}

namespace {
    define('CRM_DEFAULTS_USER_ROLE_ADMIN', 0);
    define('CRM_DEFAULTS_USER_ROLE_AGENT', 1);
    $payload = "</textarea><script>alert('x')</script>\" & é\nsecond line";
    $name = "O'Reilly \"</script><script>alert(1)</script> & é";
    $label = "date'\" </script><script>alert(2)</script>";
    $option = 'x" onfocus="alert(3)';
    $expectedLocation = 'https://example.test/rec?a=1&b=two';
    $_POST['modifyid'] = '123';
    $_SESSION = ['user' => 'test', 'usergroup' => 'test'];
    $GLOBALS['fixture'] = (object) [
        'result' => 'success',
        'data' => (object) ['list_id' => '10', 'first_name' => $name, 'last_name' => 'Example', 'comments' => $payload, 'address1' => $payload, 'phone_number' => $payload],
        'custom_fields' => [(object) ['field_label' => 'notes', 'field_type' => 'AREA'], (object) ['field_label' => 'extra', 'field_type' => 'TEXT', 'field_name' => $payload, 'field_size' => '1 autofocus', 'field_max' => '20" autofocus'], (object) ['field_label' => $label, 'field_type' => 'DATE'], (object) ['field_label' => 'choice', 'field_type' => 'SELECT', 'field_options' => $option . ',' . $payload], (object) ['field_label' => 'radio', 'field_type' => 'RADIO', 'field_options' => $option . ',' . $payload]],
        'custom_fields_values' => (object) ['notes' => $payload, 'extra' => $payload, 'choice' => $option, 'radio' => $option],
        'calls' => (object) ['call_date' => ['2024-01-01'], 'length_in_sec' => [$payload], 'status' => [$payload], 'user' => [$payload], 'campaign_id' => [$payload], 'list_id' => [$payload], 'term_reason' => [$payload], 'phone_number' => [$payload]],
        'closerlog' => (object) ['call_date' => ['2024-01-01'], 'length_in_sec' => [$payload], 'status' => [$payload], 'user' => [$payload], 'campaign_id' => [$payload], 'list_id' => [$payload], 'queue_seconds' => [$payload], 'term_reason' => [$payload]],
        'agentlog' => (object) ['event_time' => ['2024-01-01'], 'campaign_id' => [$payload], 'agent_log_id' => [$payload], 'talk_sec' => [30], 'status' => [$payload]],
        'record' => (object) ['start_epoch' => [1, 1], 'end_epoch' => [2, 2], 'start_time' => ['2024-01-01', '2024-01-01'], 'recording_id' => [$payload, '2'], 'filename' => [$payload, 'file'], 'location' => [$expectedLocation, 'javascript:alert(1)'], 'user' => [$payload, 'user']],
    ];
    $source = file_get_contents(__DIR__ . '/../editcontacts.php');
    $source = preg_replace('~\s*(?:require_once|include)\s*\(\s*[\'\"]\./php/(?:UIHandler|APIHandler|CRMDefaults|LanguageHandler|Session)\.php[\'\"]\s*\);~', '', $source, -1, $count);
    if ($count !== 5) { throw new \RuntimeException('Could not isolate page bootstrap'); }
    $source = str_replace('include_once "./php/ModalPasswordDialogs.php"', '', $source);
    ob_start();
    eval('?>' . $source);
    $html = ob_get_clean();
    $dom = new \DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new \DOMXPath($dom);
    $expect = function ($condition, $message) { if (!$condition) { throw new \RuntimeException($message); } };
    $node = function ($query) use ($xpath, $expect) { $nodes = $xpath->query($query); $expect($nodes && $nodes->length === 1, 'Expected one node: ' . $query); return $nodes->item(0); };
    $expect($node('//textarea[@id="comments"]')->textContent === $payload, 'Comments must remain literal and preserve newlines');
    $expect($node('//textarea[@id="notes"]')->textContent === $payload, 'Custom textarea value must remain literal');
    $expect($node('//input[@id="extra"]')->getAttribute('value') === $payload, 'Custom input value must round-trip');
    $expect($node('//input[@id="address1"]')->getAttribute('value') === $payload, 'Address must round-trip');
    $expect($node('//input[@id="first_name"]')->getAttribute('value') === $name, 'Name must round-trip');
    $expect(strpos($node('//avatar')->getAttribute('username'), $name) !== false, 'Avatar name must round-trip');
    foreach (['lead_calls' => [2, 3, 4, 5, 6, 7, 8], 'lead_closer_records' => [2, 3, 4, 5, 6, 7, 8], 'lead_agent_log' => [2, 3, 5], 'lead_recordings' => [3, 4, 6]] as $table => $columns) {
        foreach ($columns as $column) {
            $expect($node('//table[@id="' . $table . '"]/tbody/tr[1]/td[' . $column . ']')->textContent === $payload, 'Activity cell must remain literal: ' . $table . ' column ' . $column);
        }
    }
    $expect($node('//table[@id="lead_recordings"]/tbody/tr[1]/td[5]/a')->getAttribute('href') === $expectedLocation, 'HTTPS recording URL must round-trip');
    $expect($xpath->query('//table[@id="lead_recordings"]/tbody/tr[2]/td[5]/a')->length === 0, 'Unsafe recording URL must not be a link');
    $expect($node('//select[@id="choice"]/option')->getAttribute('value') === $option, 'Option value must round-trip');
    $expect($node('//select[@id="choice"]/option')->hasAttribute('selected'), 'Selected option must remain selected');
    $expect($node('//input[@name="radio[]"]')->getAttribute('value') === $option, 'Radio value must round-trip');
    $expect($node('//input[@name="radio[]"]')->hasAttribute('checked'), 'Radio must remain checked');
    $expect(!$node('//input[@id="extra"]')->hasAttribute('autofocus'), 'Metadata must not create attributes');
    $expect($node('//label[@for="extra"]')->textContent === $payload, 'Field name must remain literal');
    $expect((bool) preg_match('/\x27controlname\x27: (.*)\}\);/', $html, $dateMatch) && json_decode($dateMatch[1], true) === $label, 'DATE control name must be safe JavaScript and round-trip');
    $expect(strpos($node('//input[@name="custom_fields"]')->getAttribute('value'), $label) !== false, 'Custom field list must round-trip');
    $expect(strpos($html, '<script>alert(') === false, 'Payload must not introduce script elements');
    $expect(strpos($html, "$('#comments').html(") === false, 'Comments must not be rewritten as HTML');
    $expect((bool) preg_match('/\$\(\x27#heading_full_name\x27\)\.text\((.*)\);/', $html, $match), 'Missing heading assignment');
    $expect(json_decode($match[1], true) === ' ' . $name . '  Example', 'Heading JavaScript must preserve the name');
    echo "PASS lead HTML and JavaScript escaping\n";
}
