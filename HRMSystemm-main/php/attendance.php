<?php
require_once 'config.php';
date_default_timezone_set('Asia/Manila');

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0');

function attendanceRespond(bool $success, string $message = '', array $extra = []): void {
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra));
    exit;
}

function ensureAttendanceSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS attendance_records (
        id INT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        work_date DATE NOT NULL,
        clock_in DATETIME NOT NULL,
        clock_out DATETIME NULL,
        status ENUM('on_time','late') NOT NULL DEFAULT 'on_time',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_attendance_employee_date (employee_id, work_date),
        KEY idx_attendance_date (work_date),
        CONSTRAINT fk_attendance_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function attendanceUser(PDO $pdo): array {
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId < 1) {
        http_response_code(401);
        attendanceRespond(false, 'Your session has expired. Please sign in again.');
    }
    $stmt = $pdo->prepare('SELECT id, full_name, email, position, status FROM employees WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user || $user['status'] !== 'approved') {
        http_response_code(403);
        attendanceRespond(false, 'Your employee account is not active.');
    }
    return $user;
}

function isPrivilegedPosition(string $position): bool {
    return $position === 'Administrator' || stripos($position, 'HR') !== false || strcasecmp($position, 'Human Resources') === 0;
}

function durationSeconds(?string $start, ?string $end = null): int {
    if (!$start) return 0;
    $startTime = strtotime($start);
    $endTime = $end ? strtotime($end) : time();
    return max(0, $endTime - $startTime);
}

function attendanceRow(array $row): array {
    return [
        'id' => (int)$row['id'],
        'work_date' => $row['work_date'],
        'clock_in' => $row['clock_in'],
        'clock_out' => $row['clock_out'],
        'status' => $row['status'],
        'duration_seconds' => durationSeconds($row['clock_in'], $row['clock_out']),
    ];
}

ensureAttendanceSchema($pdo);
$user = attendanceUser($pdo);
$action = $_GET['action'] ?? $_POST['action'] ?? 'mine';

if ($action === 'mine') {
    if (isPrivilegedPosition($user['position'])) {
        http_response_code(403);
        attendanceRespond(false, 'Attendance time clock is for employee accounts only.');
    }
    $today = date('Y-m-d');
    $todayStmt = $pdo->prepare('SELECT * FROM attendance_records WHERE employee_id = ? AND work_date = ? LIMIT 1');
    $todayStmt->execute([$user['id'], $today]);
    $todayRow = $todayStmt->fetch();

    $logsStmt = $pdo->prepare('SELECT * FROM attendance_records WHERE employee_id = ? ORDER BY work_date DESC, id DESC LIMIT 31');
    $logsStmt->execute([$user['id']]);
    $logs = array_map('attendanceRow', $logsStmt->fetchAll());

    $monthStart = date('Y-m-01');
    $weekStart = date('Y-m-d', strtotime('monday this week'));
    $statsStmt = $pdo->prepare("SELECT
        SUM(work_date >= ? AND clock_in IS NOT NULL) AS days_present,
        SUM(work_date >= ? AND status = 'late') AS lates,
        SUM(CASE WHEN work_date >= ? THEN TIMESTAMPDIFF(SECOND, clock_in, COALESCE(clock_out, NOW())) ELSE 0 END) AS week_seconds,
        SUM(CASE WHEN work_date >= ? THEN TIMESTAMPDIFF(SECOND, clock_in, COALESCE(clock_out, NOW())) ELSE 0 END) AS month_seconds
        FROM attendance_records WHERE employee_id = ?");
    $statsStmt->execute([$monthStart, $monthStart, $weekStart, $monthStart, $user['id']]);
    $stats = $statsStmt->fetch();

    $activities = [];
    foreach (array_slice($logs, 0, 5) as $log) {
        if ($log['clock_out']) $activities[] = ['type' => 'clock_out', 'occurred_at' => $log['clock_out']];
        $activities[] = ['type' => $log['status'] === 'late' ? 'late_clock_in' : 'clock_in', 'occurred_at' => $log['clock_in']];
    }
    usort($activities, static fn($a, $b) => strcmp($b['occurred_at'], $a['occurred_at']));

    attendanceRespond(true, '', [
        'server_now' => date('Y-m-d H:i:s'),
        'today' => $todayRow ? attendanceRow($todayRow) : null,
        'logs' => $logs,
        'activities' => array_slice($activities, 0, 8),
        'stats' => [
            'days_present' => (int)($stats['days_present'] ?? 0),
            'lates' => (int)($stats['lates'] ?? 0),
            'week_seconds' => (int)($stats['week_seconds'] ?? 0),
            'month_seconds' => (int)($stats['month_seconds'] ?? 0),
        ],
    ]);
}

if ($action === 'clock' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isPrivilegedPosition($user['position'])) {
        http_response_code(403);
        attendanceRespond(false, 'Attendance time clock is for employee accounts only.');
    }
    $pdo->beginTransaction();
    try {
        $today = date('Y-m-d');
        $stmt = $pdo->prepare('SELECT * FROM attendance_records WHERE employee_id = ? AND work_date = ? FOR UPDATE');
        $stmt->execute([$user['id'], $today]);
        $record = $stmt->fetch();
        if (!$record) {
            $now = date('Y-m-d H:i:s');
            $lateAfter = strtotime($today . ' 08:15:00');
            $status = time() > $lateAfter ? 'late' : 'on_time';
            $insert = $pdo->prepare('INSERT INTO attendance_records (employee_id, work_date, clock_in, status) VALUES (?, ?, ?, ?)');
            $insert->execute([$user['id'], $today, $now, $status]);
            $id = (int)$pdo->lastInsertId();
            $pdo->commit();
            attendanceRespond(true, 'Time in recorded at ' . date('g:i:s A') . '.', ['event' => 'clock_in', 'record_id' => $id]);
        }
        if ($record['clock_out']) {
            $pdo->rollBack();
            attendanceRespond(false, 'Today\'s time in and time out are already complete.');
        }
        $now = date('Y-m-d H:i:s');
        $update = $pdo->prepare('UPDATE attendance_records SET clock_out = ? WHERE id = ? AND clock_out IS NULL');
        $update->execute([$now, $record['id']]);
        $pdo->commit();
        attendanceRespond(true, 'Time out recorded at ' . date('g:i:s A') . '.', ['event' => 'clock_out', 'record_id' => (int)$record['id']]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        attendanceRespond(false, 'Attendance could not be recorded. Please try again.');
    }
}

if ($action === 'admin') {
    if ($user['position'] !== 'Administrator') {
        http_response_code(403);
        attendanceRespond(false, 'Administrator access is required.');
    }
    $date = trim($_GET['date'] ?? date('Y-m-d'));
    $validDate = DateTime::createFromFormat('Y-m-d', $date);
    if (!$validDate || $validDate->format('Y-m-d') !== $date) attendanceRespond(false, 'Invalid attendance date.');

    $stmt = $pdo->prepare("SELECT e.id AS employee_id, e.full_name, e.email, e.position, a.id, a.work_date, a.clock_in, a.clock_out, a.status
        FROM employees e LEFT JOIN attendance_records a ON a.employee_id = e.id AND a.work_date = ?
        WHERE e.status = 'approved' AND e.position <> 'Administrator' AND e.position NOT LIKE '%HR%'
        ORDER BY e.full_name");
    $stmt->execute([$date]);
    $records = [];
    foreach ($stmt->fetchAll() as $row) {
        $records[] = [
            'employee_id' => (int)$row['employee_id'], 'full_name' => $row['full_name'], 'email' => $row['email'], 'position' => $row['position'],
            'clock_in' => $row['clock_in'], 'clock_out' => $row['clock_out'], 'status' => $row['status'] ?: 'not_clocked_in',
            'duration_seconds' => $row['clock_in'] ? durationSeconds($row['clock_in'], $row['clock_out']) : 0,
        ];
    }
    $present = count(array_filter($records, static fn($r) => $r['clock_in']));
    $late = count(array_filter($records, static fn($r) => $r['status'] === 'late'));
    $absent = $date < date('Y-m-d') ? count($records) - $present : 0;

    $activityStmt = $pdo->query("SELECT a.clock_in, a.clock_out, a.status, e.full_name FROM attendance_records a JOIN employees e ON e.id = a.employee_id ORDER BY GREATEST(a.clock_in, COALESCE(a.clock_out, a.clock_in)) DESC LIMIT 8");
    $activities = [];
    foreach ($activityStmt->fetchAll() as $row) {
        if ($row['clock_out']) $activities[] = ['employee' => $row['full_name'], 'type' => 'clock_out', 'occurred_at' => $row['clock_out']];
        $activities[] = ['employee' => $row['full_name'], 'type' => $row['status'] === 'late' ? 'late_clock_in' : 'clock_in', 'occurred_at' => $row['clock_in']];
    }
    usort($activities, static fn($a, $b) => strcmp($b['occurred_at'], $a['occurred_at']));
    attendanceRespond(true, '', ['date' => $date, 'records' => $records, 'stats' => ['present' => $present, 'late' => $late, 'absent' => $absent], 'activities' => array_slice($activities, 0, 8)]);
}

http_response_code(400);
attendanceRespond(false, 'Invalid attendance action.');
