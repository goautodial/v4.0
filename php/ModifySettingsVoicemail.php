<?php
/**
 * @file        ModifySettingsVoicemail.php
 * @brief       API to handle voicemail variables
 * @copyright   Copyright (c) 2018 GOautodial Inc.
 * @author		Demian Lizandro A, Biscocho
 * @author      Alexander Jim H. Abenoja
 * @author		Jerico James F. Milo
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

// Security issue #10046 reported by Muhammad Subhan: https://goautodial.org/issues/10046
require_once(__DIR__ . '/CRMDefaults.php');
require_once(__DIR__ . '/SessionHandler.php');
$session_class = new \creamy\SessionHandler();
if (empty($_SESSION['username']) || empty($_SESSION['userid']) || empty($_SESSION['user'])) {
	http_response_code(401);
	exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	header('Allow: POST');
	http_response_code(405);
	exit;
}
if (!is_string($_SESSION['issue10046_csrf'] ?? null) || $_SESSION['issue10046_csrf'] === '' ||
	!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['issue10046_csrf'], $_POST['csrf_token'])) {
	http_response_code(403);
	exit;
}
require_once(__DIR__ . '/APIHandler.php');
require_once(__DIR__ . '/VoicemailUpdateAuthorization.php');
$api = \creamy\APIHandler::getInstance();
if (!canUpdateVoicemail($api)) {
	http_response_code(403);
	exit;
}
foreach (['modifyid', 'password', 'fullname', 'email', 'active', 'delete_vm_after_email', 'voicemail_greeting'] as $field) {
	if (isset($_POST[$field]) && !is_string($_POST[$field])) {
		http_response_code(400);
		exit;
	}
}

	// check required fields
	$validated 							= 1;
	if (!isset($_POST["modifyid"]) || $_POST["modifyid"] === '') {
		http_response_code(400);
		exit;
	}

	if ($validated === 1) {
		// collect new user data.
		$modifyid 						= ($_POST["modifyid"] ?? '');

		$pass = NULL; if (isset($_POST["password"])) {
			$pass 						= ($_POST["password"] ?? '');
			$pass 						= stripslashes($pass);
		}

		$fullname = NULL; if (isset($_POST["fullname"])) {
			$fullname 					= ($_POST["fullname"] ?? '');
			$fullname 					= stripslashes((string) $fullname);
		}

		$email = NULL; if (isset($_POST["email"])) {
			$email 						= ($_POST["email"] ?? '');
			$email 						= stripslashes((string) $email);
		}

		$active = NULL; if (isset($_POST["active"])) {
			$active 					= ($_POST["active"] ?? '');
			$active 					= stripslashes((string) $active);
		}

		$delete_vm_after_email = NULL; if (isset($_POST["delete_vm_after_email"])) {
			$delete_vm_after_email	 	= ($_POST["delete_vm_after_email"] ?? '');
			$delete_vm_after_email		= stripslashes((string) $delete_vm_after_email);
		}

		$voicemail_greeting = NULL; if (isset($_POST["voicemail_greeting"])) {
                        $voicemail_greeting                                         = ($_POST["voicemail_greeting"] ?? '');
                        $voicemail_greeting                                         = stripslashes((string) $voicemail_greeting);
                }

		$postfields 					= [
			"goAction" 					=> "goEditVoicemail",
			"voicemail_id" 					=> $modifyid,
			"pass" 						=> $pass,
			"fullname" 					=> $fullname,
			"email" 					=> $email,
			"active" 					=> $active,
			"delete_vm_after_email" 			=> $delete_vm_after_email,
			"voicemail_greeting"				=> $voicemail_greeting
		];

		$output 						= $api->API_editVoicemail($postfields);
		$result 						= is_object($output) ? ($output->result ?? 'API request failed') : 'API request failed';

		if ($result == "success") {
			$status 					= 1;
		} else {
			$status 					= $result;
		}

		echo json_encode($status);
	}
?>
