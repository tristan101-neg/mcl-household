<?php
/**
 * LABOR MODULE — backend additions
 * ---------------------------------
 * Your `api.php` wasn't part of the files you sent me, so I can't edit it
 * directly. This file gives you the two pieces you need to merge in:
 *
 *   1. The SQL to create the `workers` and `labor_entries` tables.
 *   2. PHP handlers for the two new resources ("workers" and "labor") that
 *      the frontend now calls, written to match the request/response shape
 *      app.js already expects (see api("workers", ...) / api("labor", ...)
 *      calls in app.js).
 *
 * HOW TO MERGE
 * ------------
 * Your existing api.php almost certainly does something like:
 *
 *     $resource = $_GET['resource'] ?? '';
 *     switch ($resource) {
 *         case 'projects': ...
 *         case 'billings': ...
 *         case 'expenses': ...
 *     }
 *
 * Add two more cases that call the functions below, e.g.:
 *
 *     case 'workers': handle_workers($pdo, $action, $input); break;
 *     case 'labor':   handle_labor($pdo, $action, $input);   break;
 *
 * Adjust `$pdo`, the auth/session guard, and the input-reading line
 * (`json_decode(file_get_contents('php://input'), true)`) to match however
 * your existing api.php already does it — this file assumes the common
 * PDO + JSON-body pattern used by the rest of your app.
 */

/* -------------------------------------------------------------------- */
/* 1. SCHEMA                                                             */
/* -------------------------------------------------------------------- */
/*
CREATE TABLE IF NOT EXISTS workers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  role ENUM('Helper','Skilled','Foreman') NOT NULL DEFAULT 'Helper',
  daily_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes VARCHAR(255) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS labor_entries (
  id INT AUTO_INCREMENT PRIMARY KEY,
  project_id INT NOT NULL,
  billing_id INT DEFAULT NULL,
  worker_id INT DEFAULT NULL,
  worker_name VARCHAR(150) NOT NULL,
  role ENUM('Helper','Skilled','Foreman') NOT NULL DEFAULT 'Helper',
  labor_date DATE NOT NULL,
  days DECIMAL(6,2) NOT NULL DEFAULT 0,
  rate_per_day DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  remarks VARCHAR(255) DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE SET NULL,
  FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
*/

/* -------------------------------------------------------------------- */
/* 2. HANDLERS                                                           */
/* -------------------------------------------------------------------- */

function handle_workers(PDO $pdo, string $action, array $input): void {
    switch ($action) {
        case 'list': {
            $stmt = $pdo->query("SELECT * FROM workers ORDER BY name ASC");
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            break;
        }
        case 'add': {
            $name = trim($input['name'] ?? '');
            $role = in_array($input['role'] ?? '', ['Helper','Skilled','Foreman'], true) ? $input['role'] : 'Helper';
            $rate = (float)($input['daily_rate'] ?? 0);
            $notes = trim($input['notes'] ?? '');

            if ($name === '') { http_response_code(400); echo json_encode(['error' => 'Worker name is required.']); return; }
            if ($rate <= 0) { http_response_code(400); echo json_encode(['error' => 'Daily rate must be greater than zero.']); return; }

            $stmt = $pdo->prepare("INSERT INTO workers (name, role, daily_rate, notes, active) VALUES (?, ?, ?, ?, 1)");
            $stmt->execute([$name, $role, $rate, $notes ?: null]);
            echo json_encode(['id' => (int)$pdo->lastInsertId()]);
            break;
        }
        case 'edit': {
            $id = (int)($input['id'] ?? 0);
            $name = trim($input['name'] ?? '');
            $role = in_array($input['role'] ?? '', ['Helper','Skilled','Foreman'], true) ? $input['role'] : 'Helper';
            $rate = (float)($input['daily_rate'] ?? 0);
            $notes = trim($input['notes'] ?? '');

            if (!$id) { http_response_code(400); echo json_encode(['error' => 'Missing worker id.']); return; }
            if ($name === '') { http_response_code(400); echo json_encode(['error' => 'Worker name is required.']); return; }

            $stmt = $pdo->prepare("UPDATE workers SET name = ?, role = ?, daily_rate = ?, notes = ? WHERE id = ?");
            $stmt->execute([$name, $role, $rate, $notes ?: null, $id]);
            echo json_encode(['id' => $id]);
            break;
        }
        case 'delete': {
            $id = (int)($input['id'] ?? 0);
            if (!$id) { http_response_code(400); echo json_encode(['error' => 'Missing worker id.']); return; }
            // Soft-disable instead of a hard delete so historical labor
            // entries that reference this worker keep their worker_name.
            // Switch to a real DELETE if you'd rather remove the row outright.
            $stmt = $pdo->prepare("UPDATE workers SET active = 0 WHERE id = ?");
            $stmt->execute([$id]);
            echo json_encode(['id' => $id, 'deleted' => true]);
            break;
        }
        default:
            http_response_code(400);
            echo json_encode(['error' => 'Unknown workers action.']);
    }
}

function handle_labor(PDO $pdo, string $action, array $input): void {
    switch ($action) {
        case 'list': {
            $stmt = $pdo->query("SELECT * FROM labor_entries ORDER BY labor_date DESC, id DESC");
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            break;
        }
        case 'add':
        case 'edit': {
            $id = (int)($input['id'] ?? 0);
            $projectId = (int)($input['project_id'] ?? 0);
            $billingId = isset($input['billing_id']) && $input['billing_id'] !== '' ? (int)$input['billing_id'] : null;
            $workerId = isset($input['worker_id']) && $input['worker_id'] !== '' ? (int)$input['worker_id'] : null;
            $workerName = trim($input['worker_name'] ?? '');
            $role = in_array($input['role'] ?? '', ['Helper','Skilled','Foreman'], true) ? $input['role'] : 'Helper';
            $date = $input['labor_date'] ?? date('Y-m-d');
            $days = (float)($input['days'] ?? 0);
            $rate = (float)($input['rate_per_day'] ?? 0);
            $amount = isset($input['amount']) ? (float)$input['amount'] : ($days * $rate);
            $remarks = trim($input['remarks'] ?? '');

            if (!$projectId) { http_response_code(400); echo json_encode(['error' => 'Please select a project.']); return; }
            if (!$billingId) { http_response_code(400); echo json_encode(['error' => 'A labor entry must be associated with a valid billing record.']); return; }
            if ($workerName === '') { http_response_code(400); echo json_encode(['error' => 'Please select a worker.']); return; }
            if ($days <= 0 || $rate <= 0) { http_response_code(400); echo json_encode(['error' => 'Days worked and rate per day must be greater than zero.']); return; }

            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO labor_entries
                    (project_id, billing_id, worker_id, worker_name, role, labor_date, days, rate_per_day, amount, remarks)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$projectId, $billingId, $workerId, $workerName, $role, $date, $days, $rate, $amount, $remarks ?: null]);
                echo json_encode(['id' => (int)$pdo->lastInsertId(), 'amount' => $amount]);
            } else {
                if (!$id) { http_response_code(400); echo json_encode(['error' => 'Missing labor entry id.']); return; }
                $stmt = $pdo->prepare("UPDATE labor_entries SET
                    project_id = ?, billing_id = ?, worker_id = ?, worker_name = ?, role = ?,
                    labor_date = ?, days = ?, rate_per_day = ?, amount = ?, remarks = ?
                    WHERE id = ?");
                $stmt->execute([$projectId, $billingId, $workerId, $workerName, $role, $date, $days, $rate, $amount, $remarks ?: null, $id]);
                echo json_encode(['id' => $id, 'amount' => $amount]);
            }
            break;
        }
        case 'delete': {
            $id = (int)($input['id'] ?? 0);
            if (!$id) { http_response_code(400); echo json_encode(['error' => 'Missing labor entry id.']); return; }
            $stmt = $pdo->prepare("DELETE FROM labor_entries WHERE id = ?");
            $stmt->execute([$id]);
            echo json_encode(['id' => $id, 'deleted' => true]);
            break;
        }
        default:
            http_response_code(400);
            echo json_encode(['error' => 'Unknown labor action.']);
    }
}
