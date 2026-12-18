<?php
/**
 * @file        AddLoadLeads.php
 * @brief       Handles Upload Leads Request
 * @copyright   Copyright (C) GOautodial Inc.
 * @author      Noel Umandap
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

//ini_set('display_errors',1);
//error_reporting(E_ALL);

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

	require_once(__DIR__ . '/APIHandler.php');
	require_once(__DIR__ . '/CRMDefaults.php');
	$api = \creamy\APIHandler::getInstance();

	ini_set('memory_limit','2048M');
	ini_set('upload_max_filesize', '600M');
	ini_set('post_max_size', '600M');
	ini_set('max_execution_time', 3600);

	if (empty($_FILES['file_upload']['tmp_name']) || !is_uploaded_file($_FILES['file_upload']['tmp_name'])) {
		print_r(json_encode([
			'result' => 'error',
			'msg' => 'No upload file was provided.',
			'dups' => []
		]));
		exit;
	}

	$postfields = [
		'goFileMe' => curl_file_create($_FILES['file_upload']['tmp_name'], $_FILES['file_upload']['type'] ?? 'text/csv', $_FILES["file_upload"]["name"] ?? 'leads.csv'),
		'goListId' => ($_REQUEST['list_id'] ?? ''),
		'goDupcheck' => ($_REQUEST['goDupcheck'] ?? ''),
		'phone_code_override' => ($_REQUEST['phone_code_override'] ?? '')
	];

	//customizations
	$postfields["custom_delimiter"] = LEADUPLOAD_CUSTOM_DELIMITER;

	//if(LEADUPLOAD_LEAD_MAPPING === "y"){
                if(!isset($_POST["LeadMapSubmit"]))
                        $postfields["goAction"]       = "goUploadMe";
                elseif(isset($_POST["LeadMapSubmit"]) && $_POST["LeadMapSubmit"] === "1")
                        $postfields["goAction"]       = "goUploadMe";
		elseif(isset($_POST["LeadMapSubmit"]) && $_POST["LeadMapSubmit"] === "0")
                        $postfields["goAction"]       = "goReadUpload";
		else
			die("Couldn't catch Action");
        /*}else{
                $postfields["goAction"]       = "goUploadMe";
        }*/

	//if(LEADUPLOAD_LEAD_MAPPING === "y" && isset($_POST["LeadMapSubmit"]) && $_POST["LeadMapSubmit"] === "1"){
	if(isset($_POST["LeadMapSubmit"]) && $_POST["LeadMapSubmit"] === "1"){
                			$map_data = ($_POST["map_data"] ?? []);
		$map_data = is_array($map_data) ? implode(",", $map_data) : (string) $map_data;
		$postfields["lead_mapping_data"] = $map_data;

		$map_fields = ($_POST["map_fields"] ?? []);
		$map_fields = is_array($map_fields) ? implode(",", $map_fields) : (string) $map_fields;
		$postfields["lead_mapping_fields"] = $map_fields;

		$postfields["lead_mapping"] = "y";
		//$postfields["lead_mapping"] = LEADUPLOAD_LEAD_MAPPING;
	}

	$res = [];
	$return = $api->API_Upload("goUploadLeads", $postfields, "data");
	$output = $return["output"];
	$data = $return["data"];

	//if(LEADUPLOAD_LEAD_MAPPING === "y" && ($_POST["LeadMapSubmit"] ?? '') === "0"){
	if(isset($_POST["LeadMapSubmit"]) && $_POST["LeadMapSubmit"] === "0"){
		print_r($data);
	}else{

		$res["result"] = is_object($output) ? ($output->result ?? 'error') : 'error';
		$res["msg"] = is_object($output) ? ($output->message ?? '') : '';
		$res["dups"] = is_object($output) ? ($output->duplicates ?? []) : [];
		print_r(json_encode($res));
		//var_dump($data);
	}
?>
