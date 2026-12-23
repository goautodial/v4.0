<?php
/**
 * @file        AddGoogleSheet.php
 * @brief       Handles Add to Google Sheet Request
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
// Security issue #10058 reported by Muhammad Subhan: https://goautodial.org/issues/10058
require_once(__DIR__ . '/SessionHandler.php');
$session_class = new \creamy\SessionHandler();
if (empty($_SESSION['username']) || empty($_SESSION['userid'])) {
	http_response_code(401);
	exit('0');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	header('Allow: POST');
	http_response_code(405);
	exit('0');
}
if (!is_string($_SESSION['issue10058_csrf'] ?? null) || $_SESSION['issue10058_csrf'] === '' ||
	!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['issue10058_csrf'], $_POST['csrf_token'])) {
	http_response_code(403);
	exit('0');
}
require_once(__DIR__ . '/APIHandler.php');
$api = \creamy\APIHandler::getInstance();
if (($_SESSION['userrole'] ?? null) !== CRM_DEFAULTS_USER_ROLE_ADMIN) {
	try {
		$permission = !empty($_SESSION['usergroup']) && isset($_SESSION['userrole']) ? $api->goGetPermissions('campaign') : null;
	} catch (\Throwable $e) {
		$permission = null;
	}
	if (($permission->campaign_update ?? null) !== 'U') {
		http_response_code(403);
		exit('0');
	}
}

	$google_sheet_ids = explode(" ", ($_POST['old_google_sheet_ids'] ?? ''));

	if(in_array(($_POST['google_sheet_id'] ?? ''), (is_array($google_sheet_ids) ? $google_sheet_ids : []))){
		$new_sheet_ids = ($_POST['old_google_sheet_ids'] ?? '');
	}else{
		$new_sheet_ids = ($_POST['old_google_sheet_ids'] ?? '')." ".($_POST['google_sheet_id'] ?? '');
	}

/*
	$url = gourl."/goCampaigns/goAPI.php"; # URL to GoAutoDial API file
	$postfields["goUser"] 						= goUser; #Username goes here. (required)
	$postfields["goPass"] 						= goPass; #Password goes here. (required)
	$postfields["goAction"] 					= "goUpdateCampaignGoogleSheet"; #action performed by the [[API:Functions]]
	$postfields["responsetype"] 			= responsetype; #json (required)
	$postfields["hostname"] 					= $_SERVER['REMOTE_ADDR']; #Default value

	$postfields['campaign_id']  			= ($_POST['campaign_id'] ?? '');
  $postfields['google_sheet_ids']  			= trim($new_sheet_ids);
*/

  	$postfields = [
		'goAction' => 'goUpdateCampaignGoogleSheet',
		'campaign_id' => ($_POST['campaign_id'] ?? ''),
		'google_sheet_ids' => trim($new_sheet_ids)
	];

	$output = $api->API_updateCampaignGoogleSheet($postfields);

	if ($output->result=="success") {
		echo json_encode(1);
	} else {
		echo json_encode(0);
	}

?>
