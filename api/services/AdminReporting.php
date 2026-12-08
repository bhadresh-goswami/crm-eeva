<?php

final class AdminReporting
{
    private const TASK_REPORTS = ['tasks', 'feedback', 'workload', 'revenue'];
    private const MAX_EXPORT = 50000;

    public function __construct(private PDO $conn) {}

    public function filters(): array
    {
        $queries = [
            'clients' => "SELECT id, COALESCE(NULLIF(company_name, ''), name) AS name FROM clients ORDER BY name, id",
            'employees' => 'SELECT id, name FROM users ORDER BY name, id',
            'types' => 'SELECT id, name FROM task_types ORDER BY name, id',
            'statuses' => 'SELECT id, name FROM task_status_master ORDER BY name, id',
            'payment_statuses' => 'SELECT id, name FROM payment_status_master ORDER BY name, id',
            'client_statuses' => 'SELECT DISTINCT status AS id, status AS name FROM clients WHERE status IS NOT NULL ORDER BY name',
            'contact_statuses' => 'SELECT DISTINCT status AS id, status AS name FROM client_pocs WHERE status IS NOT NULL ORDER BY name',
            'candidate_statuses' => 'SELECT DISTINCT Status AS id, Status AS name FROM candidates WHERE Status IS NOT NULL ORDER BY name',
            'employee_statuses' => 'SELECT DISTINCT status AS id, status AS name FROM users WHERE status IS NOT NULL ORDER BY name',
        ];
        return array_map(fn ($sql) => $this->conn->query($sql)->fetchAll(PDO::FETCH_ASSOC), $queries);
    }

    public function read(string $report, array $filters): array
    {
        foreach (['from', 'to', 'client', 'employee', 'type', 'status', 'payment_status', 'directory_status', 'rating', 'search', 'export', 'page'] as $key) {
            if (isset($filters[$key]) && !is_string($filters[$key])) {
                throw new InvalidArgumentException('Choose valid report filters.');
            }
        }
        $params = [];
        $dates = $this->dates($filters);
        $query = in_array($report, self::TASK_REPORTS, true)
            ? $this->taskQuery($report, $filters, $dates, $params)
            : $this->directoryQuery($report, $filters, $dates, $params);

        $summary = $this->run('SELECT COUNT(*) AS total' .
            ($report === 'revenue' ? ', COALESCE(SUM(amount), 0) AS amount' : '') .
            " FROM ({$query}) results", $params)->fetch(PDO::FETCH_ASSOC);
        $total = (int)$summary['total'];
        $export = ($filters['export'] ?? '') === '1';
        if ($export && $total > self::MAX_EXPORT) {
            throw new InvalidArgumentException('Narrow your filters to export 50,000 rows or fewer.');
        }
        $size = $export ? self::MAX_EXPORT + 1 : 50;
        $pages = max(1, (int)ceil($total / $size));
        $page = $export ? 1 : min($pages, max(1, (int)($filters['page'] ?? 1)));
        $offset = ($page - 1) * $size;
        $order = in_array($report, ['workload', 'clients', 'contacts', 'candidates'], true)
            ? 'name, id' : 'scheduled_at DESC, id DESC';
        $rows = $this->run("{$query} ORDER BY {$order} LIMIT {$size} OFFSET {$offset}", $params)->fetchAll(PDO::FETCH_ASSOC);
        if ($export && count($rows) > self::MAX_EXPORT) {
            throw new InvalidArgumentException('Narrow your filters to export 50,000 rows or fewer.');
        }
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'amount' => $summary['amount'] ?? null];
    }

    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->conn->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function dates(array $filters): array
    {
        $et = new DateTimeZone('America/New_York');
        $dates = [];
        foreach (['from', 'to'] as $field) {
            $value = $filters[$field] ?? '';
            if ($value === '') continue;
            $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $et) : false;
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException('Enter valid dates.');
            }
            $dates[$field] = $date;
        }
        if (isset($dates['from'], $dates['to']) && $dates['from'] > $dates['to']) {
            throw new InvalidArgumentException('The start date must be before or equal to the end date.');
        }
        return $dates;
    }

    private function equal(array &$where, array &$params, array $filters, array $columns): void
    {
        foreach ($columns as $key => $column) {
            if (empty($filters[$key])) continue;
            $where[] = "{$column} = :{$key}";
            $params[$key] = $filters[$key];
        }
    }

    private function dateRange(array &$where, array &$params, array $dates, string $column, bool $scheduled): void
    {
        foreach ($dates as $key => $date) {
            $upper = $key === 'to';
            if ($upper) $date = $date->modify('+1 day');
            $where[] = $column . ($upper ? ' < ' : ' >= ') . ':' . $key;
            $params[$key] = $scheduled
                ? $date->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d H:i:s')
                : $date->format('Y-m-d');
        }
    }

    private function directoryQuery(string $report, array $filters, array $dates, array &$params): string
    {
        [$select, $from, $client, $status] = match ($report) {
            'clients' => ["d.id, d.name, d.company_name, d.mobile, d.email, d.address, d.gst, d.billing_type",
                'clients d', 'd.id', 'd.status'],
            'contacts' => ["d.id, d.name, COALESCE(NULLIF(c.company_name, ''), c.name) AS client, d.email, d.mobile",
                'client_pocs d LEFT JOIN clients c ON c.id = d.client_id', 'd.client_id', 'd.status'],
            'candidates' => ["d.id, d.name, d.candidate_code, COALESCE(NULLIF(c.company_name, ''), c.name) AS client, d.email, d.contact_number AS mobile",
                'candidates d LEFT JOIN clients c ON c.id = d.client_id', 'd.client_id', 'd.Status'],
            default => throw new InvalidArgumentException('Choose a supported report.'),
        };
        $where = ['1 = 1'];
        $this->equal($where, $params, $filters, ['client' => $client, 'directory_status' => $status]);
        $this->dateRange($where, $params, $dates, 'd.created_at', false);
        if (!empty($filters['search'])) {
            $where[] = $report === 'clients'
                ? "CONCAT_WS(' ', d.name, d.company_name, d.email) LIKE :search"
                : "CONCAT_WS(' ', d.name, c.name, c.company_name, d.email) LIKE :search";
            $params['search'] = '%' . $filters['search'] . '%';
        }
        return "SELECT {$select}, {$status} AS status, d.created_at FROM {$from} WHERE " . implode(' AND ', $where);
    }

    private function taskQuery(string $report, array $filters, array $dates, array &$params): string
    {
        $scheduled = "TIMESTAMP(t.due_date, COALESCE(t.start_time, '00:00:00'))";
        $status = "REPLACE(LOWER(TRIM(COALESCE(ts.name, ''))), '_', ' ')";
        $completed = "{$status} IN ('completed','success','rejected')";
        $where = ['1 = 1'];
        $this->dateRange($where, $params, $dates, $scheduled, true);
        $this->equal($where, $params, $filters, ['client' => 't.client_id', 'status' => 't.status_id',
            'type' => 't.task_type_id', 'payment_status' => 't.payment_status_id']);
        if ($report !== 'workload') {
            $this->equal($where, $params, $filters, ['employee' => 'a.user_id']);
        }
        if (!empty($filters['search']) && $report !== 'workload') {
            $where[] = "CONCAT_WS(' ', t.id, t.title, c.name, c.company_name, candidate.name) LIKE :search";
            $params['search'] = '%' . $filters['search'] . '%';
        }
        $joins = "
            FROM tasks t
            LEFT JOIN task_status_master ts ON ts.id = t.status_id
            LEFT JOIN task_assignments a ON a.id = (
                SELECT latest.id FROM task_assignments latest WHERE latest.task_id = t.id
                ORDER BY latest.is_active DESC, latest.id DESC LIMIT 1
            )";
        if ($report === 'workload') {
            return $this->workload($where, $params, $filters, $joins, $status, $completed);
        }

        $joins .= "
            LEFT JOIN clients c ON c.id = t.client_id
            LEFT JOIN candidates candidate ON candidate.id = t.candidate_id
            LEFT JOIN task_types tt ON tt.id = t.task_type_id
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN payment_status_master ps ON ps.id = t.payment_status_id
            LEFT JOIN task_feedback f ON f.id = (
                SELECT MAX(latest.id) FROM task_feedback latest WHERE latest.task_id = t.id
            )";
        if ($report === 'feedback') $where[] = 'f.id IS NOT NULL';
        if ($report === 'revenue') $where[] = $completed;
        if (($filters['rating'] ?? '') === 'unrated') $where[] = 'f.overall IS NULL';
        $rating = $filters['rating'] ?? '';
        if ($rating === 'rated') $where[] = 'f.overall IS NOT NULL';
        if (in_array($rating, ['3', '4', '5'], true)) {
            $where[] = 'f.overall >= :minimum_rating';
            $params['minimum_rating'] = $rating;
        }
        $select = "t.id, t.title, COALESCE(NULLIF(c.company_name, ''), c.name) AS client, candidate.name AS candidate,
            u.name AS employee, tt.name AS task_type, ts.name AS status, {$scheduled} AS scheduled_at,
            f.overall AS rating, ps.name AS payment_status, COALESCE(t.total_amount, 0) AS amount";
        if ($report === 'feedback') {
            $select .= ', f.communication, f.technical, f.confidence, f.strengths, f.area_of_improvements,
                f.recommendations, f.next_action, f.additional_feedback, f.custom_fields, f.created_at AS feedback_at';
        }
        if ($report === 'tasks') {
            $select .= ', t.duration, IF(f.id IS NULL, \'No feedback\', \'Submitted\') AS feedback_status';
        }
        if ($report === 'revenue') {
            $select .= ', t.invoice_id, t.billing_status, t.paid_at';
        }
        return "SELECT {$select} {$joins} WHERE " . implode(' AND ', $where);
    }

    private function workload(array $where, array &$params, array $filters, string $joins, string $status, string $completed): string
    {
        $taskWhere = implode(' AND ', $where);
        $staff = ["LOWER(r.name) IN ('expert', 'technical expert', 'expertlead', 'technical lead', 'team lead', 'coordinator', 'technical coordinator')"];
        $this->equal($staff, $params, $filters, ['employee' => 'u.id', 'directory_status' => 'u.status']);
        if (!empty($filters['search'])) {
            $staff[] = 'u.name LIKE :search';
            $params['search'] = '%' . $filters['search'] . '%';
        }
        $staffWhere = implode(' AND ', $staff);
        return "SELECT u.id, u.name, r.name AS role, u.status,
                COALESCE(w.assigned, 0) AS assigned, COALESCE(w.pending, 0) AS pending,
                COALESCE(w.running, 0) AS running, COALESCE(w.completed, 0) AS completed,
                COALESCE(w.cancelled, 0) AS cancelled, COALESCE(w.scheduled_minutes, 0) AS scheduled_minutes,
                COALESCE(w.work_minutes, 0) AS work_minutes
            FROM users u JOIN roles r ON r.id = u.role_id
            LEFT JOIN (
                SELECT a.user_id, COUNT(*) AS assigned,
                    SUM({$status} IN ('pending','assigned')) AS pending,
                    SUM({$status} IN ('in progress','active')) AS running,
                    SUM({$completed}) AS completed, SUM({$status} IN ('cancelled','canceled')) AS cancelled,
                    SUM(COALESCE(MOD(TIME_TO_SEC(t.end_time) - TIME_TO_SEC(t.start_time) + 86400, 86400) DIV 60, 0)) AS scheduled_minutes,
                    SUM(COALESCE(GREATEST(0, TIMESTAMPDIFF(MINUTE, t.task_start_time, t.task_end_time)), 0)) AS work_minutes
                {$joins} WHERE {$taskWhere} GROUP BY a.user_id
            ) w ON w.user_id = u.id WHERE {$staffWhere}";
    }
}
