<?php
// Security issue #10046 reported by Muhammad Subhan: https://goautodial.org/issues/10046
function canUpdateVoicemail($api): bool
{
	if (($_SESSION['userrole'] ?? null) === CRM_DEFAULTS_USER_ROLE_ADMIN) {
		return true;
	}
	if (!isset($_SESSION['userrole']) || empty($_SESSION['usergroup'])) {
		return false;
	}
	try {
		$permission = $api->goGetPermissions('voicemail');
		return ($permission->voicemail_update ?? null) === 'U';
	} catch (\Throwable $e) {
		return false;
	}
}
