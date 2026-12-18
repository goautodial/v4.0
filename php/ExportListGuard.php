<?php
/** Server-side export admission and audit, backed by the CRM database. */
class ExportListGuard {
    const LIMIT = 10;
    const WINDOW_SECONDS = 3600;
    private $db;

    public function __construct($db) { $this->db = $db; }

    public function audit($user, $ip, $group, $listId, $action) {
        $clock = $this->db->rawQuery('SELECT NOW() AS current_time');
        if (empty($clock[0]['current_time'])) {
            throw new RuntimeException('Export audit clock unavailable');
        }
        $result = $this->db->insert('go_action_logs', [
            'user' => $user, 'ip_address' => $ip, 'event_date' => $clock[0]['current_time'],
            'action' => $action, 'details' => 'list_id=' . $listId,
            'db_query' => '', 'user_group' => $group
        ]);
        if (!$result) {
            throw new RuntimeException('Export audit write failed');
        }
    }

    public function admit($user, $ip, $group, $listId) {
        // A shared lock also handles usernames equivalent under the database collation.
        $lock = 'go_list_export_admission';
        $rows = $this->db->rawQuery('SELECT GET_LOCK(?, 5) AS acquired', [$lock]);
        if (!isset($rows[0]['acquired']) || (int) $rows[0]['acquired'] !== 1) {
            throw new RuntimeException('Export lock unavailable');
        }
        try {
            $rows = $this->db->rawQuery(
                'SELECT COUNT(*) AS total FROM go_action_logs WHERE `user` = ? AND action = ? AND event_date > DATE_SUB(NOW(), INTERVAL 3600 SECOND)',
                [$user, 'LIST_EXPORT_ADMITTED']
            );
            if (!isset($rows[0]['total']) || !is_numeric($rows[0]['total'])) {
                throw new RuntimeException('Export rate query failed');
            }
            $allowed = (int) $rows[0]['total'] < self::LIMIT;
            $this->audit($user, $ip, $group, $listId, $allowed ? 'LIST_EXPORT_ADMITTED' : 'LIST_EXPORT_RATE_DENIED');
            return $allowed;
        } finally {
            $this->db->rawQuery('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
