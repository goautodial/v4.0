<?php
declare(strict_types=1);

/**
	The MIT License (MIT)

	Copyright (c) 2015 Ignacio Nieto Carvajal

	Permission is hereby granted, free of charge, to any person obtaining a copy
	of this software and associated documentation files (the "Software"), to deal
	in the Software without restriction, including without limitation the rights
	to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
	copies of the Software, and to permit persons to whom the Software is
	furnished to do so, subject to the following conditions:

	The above copyright notice and this permission notice shall be included in
	all copies or substantial portions of the Software.

	THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
	IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
	FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
	AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
	LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
	OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
	THE SOFTWARE.
*/

// Security issue #10091 reported by Muhammad Subhan: https://goautodial.org/issues/10091
require_once(__DIR__ . '/SessionHandler.php');
$session_class = new \creamy\SessionHandler();
if (empty($_SESSION['username']) || empty($_SESSION['userid'])) {
	http_response_code(401);
	exit;
}
if (($_SESSION['userrole'] ?? null) !== CRM_DEFAULTS_USER_ROLE_ADMIN) {
	http_response_code(403);
	exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	header('Allow: POST');
	http_response_code(405);
	exit;
}
if (!isset($_SESSION['issue10091_csrf']) || !is_string($_SESSION['issue10091_csrf']) || $_SESSION['issue10091_csrf'] === '' ||
	!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['issue10091_csrf'], $_POST['csrf_token'])) {
	http_response_code(403);
	exit;
}

require_once(__DIR__ . '/LanguageHandler.php');
require_once(__DIR__ . '/CRMDefaults.php');
require_once(__DIR__ . '/DbHandler.php');

$lh = \creamy\LanguageHandler::getInstance();

// check required fields
$validated = 1;
if (!isset($_POST["customerid"])) {
	$validated = 0;
}
if (!isset($_POST["customer_type"])) {
	$validated = 0;
}

if ($validated === 1) {
	$db = new \creamy\DbHandler();

	// check customer id and type
	$customerid = ($_POST["customerid"] ?? '');
	$customerType = ($_POST["customer_type"] ?? '');

	// Only configured customer tables (and the built-in contacts table) may be targeted.
	if (!is_string($customerid) || !preg_match('/^[0-9]+$/D', $customerid) || !preg_match('/[1-9]/', $customerid) ||
		!is_string($customerType) || !preg_match('/^[a-zA-Z0-9_]+$/D', $customerType)) {
		http_response_code(400);
		$lh->translateText("unable_delete_customer");
		exit;
	}
	$allowedTables = [CRM_CONTACTS_TABLE_NAME];
	$customerTypes = $db->getCustomerTypes();
	if (is_array($customerTypes)) {
		foreach ($customerTypes as $type) {
			if (isset($type['table_name']) && is_string($type['table_name'])) {
				$allowedTables[] = $type['table_name'];
			}
		}
	}
	if (!in_array($customerType, $allowedTables, true)) {
		http_response_code(403);
		$lh->translateText("unable_delete_customer");
		exit;
	}

	// delete customer
	$result = $db->deleteCustomer($customerid, $customerType);
	// analyze result
	if ($result === false) {
		ob_clean();
		$lh->translateText("unable_delete_customer");
	} else { ob_clean(); print CRM_DEFAULT_SUCCESS_RESPONSE; }
} else { ob_clean(); $lh->translateText("some_fields_missing"); }

?>
