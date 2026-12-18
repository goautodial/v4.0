<?php
declare(strict_types=1);

    /**
 * @file        DeleteList.php
 * @brief       Handles Delete List Requests
 * @copyright   Copyright (c) 2018 GOautodial Inc.
 * @author      Alexander Jim H. Abenoja  <alex@goautodial.com>
 *
 * @par <b>License</b>:
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <http://www.gnu.org/licenses/>.
*/

	// Security issue #10091 reported by Muhammad Subhan: https://goautodial.org/issues/10091
	require_once(__DIR__ . '/SessionHandler.php');
	$session_class = new \creamy\SessionHandler();
	if (empty($_SESSION['username']) || empty($_SESSION['userid']) || !isset($_SESSION['user']) || !is_string($_SESSION['user']) || $_SESSION['user'] === '' || !isset($_SESSION['usergroup']) || !is_string($_SESSION['usergroup']) || $_SESSION['usergroup'] === '') {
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

	require_once(__DIR__ . "/APIHandler.php");

	$api 										= \creamy\APIHandler::getInstance();
	$listid 									= ($_POST["listid"] ?? '');
	//$action 									= ($_POST["action"] ?? '');

	$postfields 								= [
		"goAction" 									=> "goDeleteList",
		"list_id" 									=> $listid,
		"action"									=> "delete_selected"
	];

	$output 									= $api->API_Request("goLists", $postfields);

	if ($output->result=="success") {
		$status 								= 1;
	} else {
		$status 								= $output->result;
	}

	echo json_encode($status);

?>
