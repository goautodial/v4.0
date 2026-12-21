<?php
declare(strict_types=1);

    /**
 * @file        API_getAgentInformation.php
 * @brief       Displays agents information
 * @copyright   Copyright (c) 2018 GOautodial Inc.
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

	require_once(__DIR__ . '/DashboardGuard.php');
	requireDashboardAccess();

	$target = $_REQUEST['user'] ?? null;
	if (!is_string($target) || trim($target) === '') {
		http_response_code(400);
		exit;
	}

	$api = \creamy\APIHandler::getInstance();
	$output = $api->API_getUserInfo($target);
	if (!is_object($output) || ($output->result ?? null) !== 'success' || !isset($output->data) || (!is_object($output->data) && !is_array($output->data))) {
		http_response_code(403);
		exit;
	}

	$data = $output->data;
	$fields = ['vu_user_id', 'vla_user', 'vu_full_name', 'vla_status', 'vla_campaign_id', 'vu_user_group', 'vu_phone_login', 'vl_phone_number', 'vla_conf_exten', 'vla_server_ip'];
	$copyFields = static function ($row, array $allowed): object {
		$safe = new \stdClass();
		foreach ($allowed as $field) {
			$value = is_object($row) ? ($row->{$field} ?? null) : ($row[$field] ?? null);
			if (is_scalar($value) || $value === null) {
				if ((is_object($row) && property_exists($row, $field)) || (is_array($row) && array_key_exists($field, $row))) {
					$safe->{$field} = $value;
				}
			}
		}
		return $safe;
	};
	$matchesTarget = static function ($row, string $userField, string $groupField) use ($target): bool {
		if (!is_object($row) && !is_array($row)) {
			return false;
		}
		$row = (object) $row;
		return isset($row->{$userField}, $row->{$groupField})
			&& is_string($row->{$userField}) && $row->{$userField} === $target
			&& is_string($row->{$groupField}) && $row->{$groupField} === $_SESSION['usergroup'];
	};

	// Online responses contain numeric agent rows; offline responses contain a user record.
	$entries = (array) $data;
	$rows = [];
	foreach ($entries as $key => $value) {
		if (is_int($key) || ctype_digit((string) $key)) {
			if (!$matchesTarget($value, 'vla_user', 'vu_user_group')) {
				http_response_code(403);
				exit;
			}
			$rows[$key] = $copyFields($value, $fields);
		}
	}
	if ($rows) {
		$safeData = $copyFields($data, ['incallstoday', 'outcallstoday', 'insalestoday', 'outsalestoday']);
		foreach ($rows as $key => $row) {
			$safeData->{(string) $key} = $row;
		}
		if (is_array($data) && array_is_list($data)) {
			$safeData = array_values($rows);
		}
	} elseif ($matchesTarget($data, 'user', 'user_group')) {
		$safeData = $copyFields($data, ['user', 'user_id', 'full_name', 'user_group']);
	} else {
		http_response_code(403);
		exit;
	}

	echo json_encode((object) ['result' => 'success', 'data' => $safeData]);

?>
