<?php
/**
 * @file        ActionDNC.php
 * @brief       Handles Requests For DNC
 * @copyright   Copyright (C) GOautodial Inc.
 * @author      Alexander Jim Abenoja  <alex@goautodial.com>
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
	// Security issue reported by Muhammad Subhan (issue number unknown).
	require_once(__DIR__ . '/SessionHandler.php');
	$session_class = new \creamy\SessionHandler();
	if (empty($_SESSION['username']) || empty($_SESSION['userid']) || !is_string($_SESSION['user'] ?? null) || $_SESSION['user'] === '' || !is_string($_SESSION['usergroup'] ?? null) || $_SESSION['usergroup'] === '') {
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
	if (!is_string($_SESSION['dnc_csrf'] ?? null) || $_SESSION['dnc_csrf'] === '' ||
		!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['dnc_csrf'], $_POST['csrf_token'])) {
		http_response_code(403);
		exit;
	}
	require_once(__DIR__ . '/APIHandler.php');

	$api 											= \creamy\APIHandler::getInstance();

	$campaign_id 									= ($_POST['campaign_id'] ?? '');
	$phone_numbers 									= ($_POST['phone_numbers'] ?? '');
	$stage 											= ($_POST['stageDNC'] ?? '');
	if (!is_string($campaign_id) || !is_string($phone_numbers) || !is_string($stage) || !in_array($stage, ['ADD', 'DELETE'], true)) {
		http_response_code(400);
		exit;
	}
	if ($stage === 'DELETE') {
		$permissions = $api->goGetPermissions('list');
		if (($permissions->list_delete ?? null) !== 'D') {
			http_response_code(403);
			exit;
		}
		if (($campaign_id === '' || $campaign_id === 'INTERNAL') && ($_POST['confirm_global_delete'] ?? null) !== '1') {
			http_response_code(403);
			exit;
		}
	}

    $postfields 									= [
		'goAction' 										=> 'goActionDNC',
		'campaign_id' 									=> $campaign_id,
		'phone_numbers'									=> $phone_numbers,
		'stage'											=> $stage
	];

	if ($stage === 'DELETE' && ($campaign_id === '' || $campaign_id === 'INTERNAL')) {
		$postfields['confirm_global_delete'] = '1';
	}
	$output 										= $api->API_actionDNC($postfields);

	if ($output->result=="success" ) {
		$status 									= 1;
	} else {
		$status 									= intval($output->code);
	}

	echo json_encode($status);

?>
