<?php

/**
 * AuditLogger - Reusable audit trail helper
 * 
 * Usage:
 *   $audit = new AuditLogger($pdo, $_SESSION['user_id']);
 *   $audit->logInsert('persons', $newPersonId, $newData);
 *   $audit->logUpdate('persons', $id, $oldData, $newData);
 *   $audit->logDelete('persons', $id, $oldData);
 *   $audit->logLogin($userId, $deviceName);
 *   $audit->logLogout($userId);
 *   $audit->logExport('persons', 'PDF Report');
 *   $audit->findDuplicateImport($filename, $totalRows);
 */

class AuditLogger
{
    private PDO $pdo;
    private ?int $userId;

    public function __construct(PDO $pdo, ?int $userId = null)
    {
        $this->pdo    = $pdo;
        $this->userId = $userId;
    }

    // -------------------------------------------------------
    // Public helpers
    // -------------------------------------------------------

    public function logInsert(string $table, int $recordId, array $newValues): void
    {
        $this->write('INSERT', $table, $recordId, null, $newValues);
    }

    public function logUpdate(string $table, int $recordId, array $oldValues, array $newValues): void
    {
        // Only store fields that actually changed
        $diff = $this->diff($oldValues, $newValues);
        if (empty($diff['old']) && empty($diff['new'])) {
            return; // nothing changed, skip
        }
        $this->write('UPDATE', $table, $recordId, $diff['old'], $diff['new']);
    }

    public function logDelete(string $table, int $recordId, array $oldValues): void
    {
        $this->write('DELETE', $table, $recordId, $oldValues, null);
    }

    public function logLogin(?int $userId = null, ?string $deviceName = null): void
    {
        $uid = $userId ?? $this->userId;
        $this->write('LOGIN', 'users', $uid, null, null, $uid, $deviceName);
    }

    public function logLogout(?int $userId = null): void
    {
        $uid = $userId ?? $this->userId;
        $this->write('LOGOUT', 'users', $uid, null, null, $uid);
    }

    public function logExport(string $table, string $description = ''): void
    {
        $this->write('EXPORT', $table, null, null, ['description' => $description]);
    }

    /**
     * Look up a prior successful import with the same filename AND the same
     * total row count. Used to warn the user before re-importing a file
     * that looks identical to one already processed.
     *
     * Relies on the end-of-import summary entry written in import_csv.php:
     *   $audit->logInsert('import_upload_history', 0, [
     *       'filename'   => $_SESSION['orig_filename'] ?? 'unknown',
     *       'total_rows' => count($rows),
     *   ]);
     *
     * Returns null if no matching prior import is found.
     */
    public function findDuplicateImport(string $filename, int $totalRows): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, created_at
            FROM audit_logs
            WHERE table_name = 'import_upload_history'
              AND action = 'INSERT'
              AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.filename'))   = :filename
              AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.total_rows')) = :total_rows
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $stmt->execute([
            ':filename'   => $filename,
            ':total_rows' => (string)$totalRows,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    // -------------------------------------------------------
    // Fetch helpers (for the log viewer)
    // -------------------------------------------------------

    /**
     * Get paginated logs with optional filters.
     *
     * @param array $filters  Keys: user_id, action, table_name, date_from, date_to, search
     * @param int   $page     1-based page number
     * @param int   $perPage  Rows per page
     */
    public function getLogs(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        [$where, $params] = $this->buildWhere($filters);

        $offset = ($page - 1) * $perPage;

        $sql = "
            SELECT al.*,
                   u.username,
                   u.role,
                   CONCAT(u.first_name, ' ', u.last_name) AS full_name
            FROM   audit_logs al
            LEFT JOIN users u ON u.id = al.user_id
            $where
            ORDER BY al.created_at DESC
            LIMIT  :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit',  $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset,  PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getTotalCount(array $filters = []): int
    {
        [$where, $params] = $this->buildWhere($filters);

        $sql  = "SELECT COUNT(*) FROM audit_logs al LEFT JOIN users u ON u.id = al.user_id $where";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    public function getStats(): array
    {
        $sql = "
            SELECT
                COUNT(*)                                              AS total,
                SUM(action = 'INSERT')                                AS inserts,
                SUM(action = 'UPDATE')                                AS updates,
                SUM(action = 'DELETE')                                AS deletes,
                SUM(action IN ('LOGIN','LOGOUT'))                      AS auth_events,
                SUM(action = 'EXPORT')                                AS exports,
                COUNT(DISTINCT user_id)                               AS unique_users,
                SUM(DATE(created_at) = CURDATE())                     AS today
            FROM audit_logs
        ";
        return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Same shape as getLogs(), but every row is guaranteed to carry the
     * acting device's name — falling back to "Unknown device" for any
     * historical rows written before device_name existed. Intended for
     * grouping the log viewer by device instead of by user.
     */
    public function getLogsByDevice(array $filters = [], int $page = 1, int $perPage = 99999): array
    {
        $logs = $this->getLogs($filters, $page, $perPage);
        foreach ($logs as &$log) {
            if (empty($log['device_name'])) {
                $log['device_name'] = 'Unknown device';
            }
        }
        return $logs;
    }

    // -------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------

    private function write(
        string  $action,
        string  $table,
        ?int    $recordId,
        ?array  $oldValues,
        ?array  $newValues,
        ?int    $overrideUserId = null,
        ?string $deviceName = null
    ): void {
        // Fall back to the acting user's name from the users table when the
        // caller didn't pass a device name explicitly.
        if ($deviceName === null) {
            $uid = $overrideUserId ?? $this->userId;
            if ($uid) {
                $stmt = $this->pdo->prepare("
                    SELECT COALESCE(NULLIF(TRIM(CONCAT_WS(' ', first_name, last_name)), ''), username)
                    FROM users WHERE id = ?
                ");
                $stmt->execute([$uid]);
                $deviceName = $stmt->fetchColumn() ?: null;
            }
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO audit_logs
                (user_id, action, table_name, record_id, old_values, new_values, ip_address, user_agent, device_name)
            VALUES
                (:user_id, :action, :table_name, :record_id, :old_values, :new_values, :ip, :ua, :device_name)
        ");

        $stmt->execute([
            ':user_id'     => $overrideUserId ?? $this->userId,
            ':action'      => $action,
            ':table_name'  => $table,
            ':record_id'   => $recordId,
            ':old_values'  => $oldValues  ? json_encode($oldValues,  JSON_UNESCAPED_UNICODE) : null,
            ':new_values'  => $newValues  ? json_encode($newValues,  JSON_UNESCAPED_UNICODE) : null,
            ':ip'          => $this->getIp(),
            ':ua'          => $_SERVER['HTTP_USER_AGENT'] ?? '',
            ':device_name' => $deviceName,
        ]);
    }

    /** Return only fields that changed, split into old/new snapshots */
    private function diff(array $old, array $new): array
    {
        $oldDiff = [];
        $newDiff = [];

        $allKeys = array_unique(array_merge(array_keys($old), array_keys($new)));
        foreach ($allKeys as $key) {
            $ov = $old[$key] ?? null;
            $nv = $new[$key] ?? null;
            if ((string)$ov !== (string)$nv) {
                $oldDiff[$key] = $ov;
                $newDiff[$key] = $nv;
            }
        }

        return ['old' => $oldDiff, 'new' => $newDiff];
    }

    private function buildWhere(array $filters): array
    {
        $conditions = [];
        $params     = [];

        if (!empty($filters['user_id'])) {
            $conditions[] = 'al.user_id = :user_id';
            $params[':user_id'] = $filters['user_id'];
        }
        if (!empty($filters['action'])) {
            $conditions[] = 'al.action = :action';
            $params[':action'] = $filters['action'];
        }
        if (!empty($filters['table_name'])) {
            $conditions[] = 'al.table_name = :table_name';
            $params[':table_name'] = $filters['table_name'];
        }
        if (!empty($filters['date_from'])) {
            $conditions[] = 'DATE(al.created_at) >= :date_from';
            $params[':date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $conditions[] = 'DATE(al.created_at) <= :date_to';
            $params[':date_to'] = $filters['date_to'];
        }
        if (!empty($filters['search'])) {
            $conditions[] = '(u.username LIKE :search OR al.table_name LIKE :search2 OR al.old_values LIKE :search3 OR al.new_values LIKE :search4)';
            $like = '%' . $filters['search'] . '%';
            $params[':search']  = $like;
            $params[':search2'] = $like;
            $params[':search3'] = $like;
            $params[':search4'] = $like;
        }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        return [$where, $params];
    }

    private function getIp(): string
    {
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'] as $key) {
            if (!empty($_SERVER[$key])) {
                return explode(',', $_SERVER[$key])[0];
            }
        }
        return '';
    }
}