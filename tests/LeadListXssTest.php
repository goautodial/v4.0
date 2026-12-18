<?php
// Run with: php tests/LeadListXssTest.php
// Regression coverage for #10091.

function expectLead($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}

class LeadListTestUI {
    public function ActionMenuForContacts($id) {
        return '<a class="edit-contact" data-id="' . $id . '">Edit</a><a class="delete-contact" data-id="' . $id . '">Delete</a>';
    }
}

$payload = '"><img src=x onerror=alert(1)> & O\'Reilly é';
$leads = (object) [];
foreach (['lead_id', 'list_id', 'first_name', 'middle_initial', 'last_name', 'phone_number', 'status'] as $field) {
    $leads->$field = [$payload];
}
$ui = new LeadListTestUI();
$i = 0;

$crm = file_get_contents(__DIR__ . '/../crm.php');
expectLead((bool) preg_match('~<tbody>\s*<\?php\s*(for\(\$i=0;.*?\?>\s*<tr>.*?</tr>\s*<\?php\s*}\s*})\s*\?>\s*</tbody>~s', $crm, $match), 'CRM lead table not found');
ob_start();
eval($match[1]);
$crmRow = ob_get_clean();

$search = file_get_contents(__DIR__ . '/../searchleads.php');
expectLead((bool) preg_match('~<tbody>\s*<\?php for\(.*?\?>\s*(<tr>.*?</tr>)~s', $search, $match), 'Search lead row not found');
$i = 0;
ob_start();
eval('?>' . $match[1]);
$searchRow = ob_get_clean();

foreach (['CRM' => $crmRow, 'search' => $searchRow] as $page => $row) {
    $dom = new DOMDocument();
    @$dom->loadHTML('<meta charset="UTF-8"><table>' . $row . '</table>');
    $xpath = new DOMXPath($dom);
    expectLead($xpath->query('//img|//*[@onerror]')->length === 0, "$page injected markup");
    $cells = $xpath->query('//td');
    expectLead($cells->length === ($page === 'CRM' ? 5 : 6), "$page cell count");
    if ($page === 'CRM') {
        expectLead($cells->item(0)->textContent === $payload, 'CRM lead ID');
        expectLead($cells->item(1)->textContent === "$payload $payload $payload", 'CRM full name');
        expectLead($cells->item(2)->textContent === $payload && $cells->item(3)->textContent === $payload, 'CRM phone and status');
        foreach ($xpath->query('//a[@data-id]') as $link) {
            expectLead($link->getAttribute('data-id') === $payload, 'CRM action ID');
        }
        expectLead($xpath->query('//a[@data-id]')->length === 3, 'CRM action links');
    } else {
        foreach ($cells as $cell) { expectLead($cell->textContent === $payload, 'Search field round-trip'); }
    }
}
echo "PASS lead list HTML escaping (#10091)\n";
