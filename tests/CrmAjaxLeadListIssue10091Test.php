<?php
// Run with: php tests/CrmAjaxLeadListIssue10091Test.php
namespace creamy {
    class APIHandler {
        public static function getInstance() { return new self(); }
        public function API_getLeads(...$args) { return (object) ['data' => $GLOBALS['ajaxLeads']]; }
    }
}
namespace {
    function ajaxLeadExpect($condition, $message) {
        if (!$condition) { throw new \RuntimeException($message); }
    }

    $payload = "\"><img src=x onerror=alert(1)> & O'Reilly é \\\ \"\n";
    $lead = (object) array_fill_keys(['lead_id', 'first_name', 'middle_initial', 'last_name', 'phone_number', 'status'], $payload);
    $skipped = clone $lead;
    $skipped->phone_number = '';
    $GLOBALS['ajaxLeads'] = [$lead, $skipped];
    $source = file_get_contents(__DIR__ . '/../php/crm/API_getLeads.php');
    $source = str_replace("require_once(__DIR__ . '/APIHandler.php');", '', $source);
    ob_start();
    eval('?>' . $source);
    $response = ob_get_clean();
    $inner = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    ajaxLeadExpect(is_string($inner), 'Outer JSON must contain a string');
    $rows = json_decode($inner, true, 512, JSON_THROW_ON_ERROR);
    ajaxLeadExpect(count($rows) === 1 && count($rows[0]) === 5, 'Expected one five-column row');

    $dom = new \DOMDocument();
    @$dom->loadHTML('<meta charset="UTF-8"><table><tr><td>' . implode('</td><td>', $rows[0]) . '</td></tr></table>');
    $xpath = new \DOMXPath($dom);
    ajaxLeadExpect($xpath->query('//img|//*[@onerror]')->length === 0, 'Injected markup');
    $cells = $xpath->query('//td');
    ajaxLeadExpect($cells->item(0)->textContent === $payload, 'Lead ID text');
    ajaxLeadExpect($cells->item(1)->textContent === "$payload $payload $payload", 'Name text');
    ajaxLeadExpect($cells->item(2)->textContent === $payload && $cells->item(3)->textContent === $payload, 'Phone and status text');
    $links = $xpath->query('//a[@data-id]');
    ajaxLeadExpect($links->length === 3, 'Expected lead and action links');
    foreach ($links as $link) { ajaxLeadExpect($link->getAttribute('data-id') === $payload, 'Lead ID attribute'); }
    ajaxLeadExpect($xpath->query('//a[contains(@class, "delete-contact")]')->length === 1, 'Delete action missing');
    echo "PASS CRM AJAX lead list escaping (#10091)\n";
}
