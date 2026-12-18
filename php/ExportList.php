<?php
/**
 * @file        ExportList.php
 * @brief       Handles Exporting of Lists
 * @copyright   Copyright (c) 2018 GOautoial Inc.
 * @author      Alexander Jim Abenoja
 * @author		Demian Lizandro A. Biscocho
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

	ini_set('memory_limit', '2048M');
	require_once(__DIR__ . '/SessionHandler.php');
	$session_class = new \creamy\SessionHandler();
	if (empty($_SESSION['user']) || !is_string($_SESSION['user'])) {
		http_response_code(401);
		exit('Authentication required.');
	}
	$list_id = $_POST['listid'] ?? null;
	if ((!is_string($list_id) && !is_int($list_id)) || !preg_match('/^[0-9]+$/D', (string) $list_id)) {
		http_response_code(400);
		exit('Invalid list ID.');
	}
	require_once(__DIR__ . '/APIHandler.php');
	$api = \creamy\APIHandler::getInstance();
	$permissions = $api->goGetPermissions('list');
	if (($permissions->list_read ?? 'N') !== 'R') {
		http_response_code(403);
		exit('Export access denied.');
	}
    require_once(__DIR__ . '/ExportListGuard.php');
    try {
        $db = \creamy\DatabaseConnectorFactory::getInstance()->getDatabaseConnectorOfType(CRM_DB_CONNECTOR_TYPE_MYSQL);
        $guard = new ExportListGuard($db);
        $exportUser = $_SESSION['user'];
        $exportIp = $_SERVER['REMOTE_ADDR'] ?? '';
        $exportGroup = is_string($_SESSION['usergroup'] ?? null) ? $_SESSION['usergroup'] : '';
        if (!$guard->admit($exportUser, $exportIp, $exportGroup, (string) $list_id)) {
            http_response_code(429);
            header('Retry-After: 3600');
            exit('Export rate limit exceeded.');
        }
    } catch (\Throwable $e) {
        error_log('Export guard unavailable: ' . $e->getMessage());
        http_response_code(503);
        exit('Export temporarily unavailable.');
    }
    $auditExport = function ($action) use ($guard, $exportUser, $exportIp, $exportGroup, $list_id) {
        try {
            $guard->audit($exportUser, $exportIp, $exportGroup, (string) $list_id, $action);
            return true;
        } catch (\Throwable $e) {
            error_log('Export audit unavailable: ' . $e->getMessage());
            return false;
        }
    };
    /*$output = $api->API_listExport($list_id);

    if ($output->result == "success") {
        //$filename = $output->getReports->filename;

        $header 								= implode(",", $output->header);
        $filename 								= "LIST_.".($_POST["listid"] ?? '')."_".date("Ymd")."_".date("His").".csv";
        //$fp = fopen($filename, 'w');

        header('Content-type: application/csv');
        header('Content-Disposition: attachment; filename='.$filename);

        echo $header."\n";

        for($i=0; $i < (isset($output->row) && is_countable($output->row) ? count($output->row) : 0); $i++){
			$row = $output->row[$i];

			// filter data replaces comma with |
			for($x=0; $x < (is_countable($row) ? count($row) : 0);$x++){
				$row_data = str_replace(",","|",$row[$x]);
				$filtered_row[] = $row_data;
			}

			$array_filtered_row = implode(",",$filtered_row);
			echo $array_filtered_row;
			echo "\n";

			$array_filtered_row = "";
			unset($filtered_row);
        }

      */

	$postfields["goAction"] = "goListExportCountRows";
	$postfields["list_id"] = $list_id;

	$row_output = $api->API_Request("goLists", $postfields);

	$limit = 20000;
	$offset = 0;

	$data_header = [];
	$data_row = "";
	$display = "";

	$postfields["goAction"] = "goListExport";

	if ($row_output->result == "success") {
		$count = $row_output->row_count;

		if($count > $limit){

			$postfields["limit"] = $limit;
			$postfields["offset"] = $offset;
			while ($offset < $count) {
				$postfields["offset"] = $offset;
				$output = $api->API_Request("goLists", $postfields);

				if (($output->result ?? '') !== 'success') {
					$auditExport('LIST_EXPORT_FAILED');
					http_response_code(403);
					exit('Failed to process export.');
				}
				if($output->result == "success"){
					if($offset === 0){
						$data_header = $output->header;
					}
					$data_row .= $output->row;
				}

				$offset += $limit;
			}
			$i = 0;

			$display = $data_row;
		} else {
			$output = $api->API_Request("goLists", $postfields);
			if (($output->result ?? '') !== 'success') {
				$auditExport('LIST_EXPORT_FAILED');
				http_response_code(403);
				exit('Failed to process export.');
			}
			$data_header = $output->header;
			$data_row = $output->row;

			$display = $data_row;
		}

		if (!$auditExport('LIST_EXPORT_COMPLETED')) {
			http_response_code(503);
			exit('Export temporarily unavailable.');
		}
		$header 								= implode(",", $data_header);
        	$filename 								= "LIST_.".($_POST["listid"] ?? '')."_".date("Ymd")."_".date("His").".csv";

	        header('Content-type: application/csv');
        	header('Content-Disposition: attachment; filename='.$filename);

	        echo $header."\n";
		echo $display;
    } else {
		$auditExport('LIST_EXPORT_FAILED');
		echo "Failed to Process Request... Please inform the administrator.";
	}

?>
