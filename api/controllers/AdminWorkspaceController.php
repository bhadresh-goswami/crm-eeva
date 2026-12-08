<?php

require_once __DIR__ . '/../services/AdminDayEndReport.php';

class AdminWorkspaceController
{
    public function report(): void
    {
        $date = $_GET['date'] ?? AdminDayEndReport::date('yesterday');
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8), (int)substr($date, 0, 4))
            || $date > AdminDayEndReport::date()) {
            http_response_code(422);
            echo json_encode(['message' => 'Choose a valid report date.']);
            return;
        }
        $reports = new AdminDayEndReport((new Database())->connect());
        $saved = $reports->saved($date);
        $report = $saved ?? $reports->calculate($date);
        $rows = $report['rows'] ?? null;
        unset($report['rows']);
        $metric = $_GET['metric'] ?? null;
        if ($metric !== null) {
            if (!in_array($metric, ['scheduled', 'pending', 'completed', 'cancelled', 'revenue', 'feedback_pending'], true)) {
                http_response_code(422);
                echo json_encode(['message' => 'Choose a report metric.']);
                return;
            }
            $field = $metric === 'revenue' ? 'completed' : $metric;
            $items = $rows === null ? null : array_values(array_filter($rows,
                static fn (array $row): bool => $field === 'scheduled' || $row[$field]));
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = 25;
            $count = count($items ?? []);
            $page = min($page, max(1, (int)ceil($count / $perPage)));
            echo json_encode(['data' => ['rows' => $items === null ? null : array_slice($items, ($page - 1) * $perPage, $perPage),
                'page' => $page, 'pages' => max(1, (int)ceil($count / $perPage)), 'total' => $count]]);
            return;
        }
        echo json_encode(['data' => $report + ['snapshot' => $saved !== null, 'details_available' => $rows !== null]]);
    }

    public function catalog(string $method): void
    {
        $conn = (new Database())->connect();
        $templates = require __DIR__ . '/../config/feedback.php';
        if ($method === 'GET') {
            $types = $conn->query('SELECT tt.id, tt.name, tt.status, fm.template_key
                FROM task_types tt LEFT JOIN task_type_feedback_templates fm ON fm.task_type_id = tt.id
                ORDER BY tt.id')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($types as &$type) {
                $type['template_key'] ??= $this->legacyTemplate($type['name'], (int)$type['id'], $templates);
            }
            unset($type);
            echo json_encode(['data' => [
                'types' => $types,
                'templates' => array_map(static fn ($template) => $template['name'], $templates),
                'roles' => $conn->query('SELECT id, name FROM roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
                'statuses' => $conn->query('SELECT id, name FROM task_status_master ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            ]]);
            return;
        }
        $input = json_decode(file_get_contents('php://input'), true);
        $name = trim((string)($input['name'] ?? ''));
        $status = $input['status'] ?? '';
        $template = $input['template_key'] ?? '';
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        if ($id === false || $id < 0 || $name === '' || strlen($name) > 255
            || !in_array($status, ['active', 'inactive'], true)
            || !is_string($template) || ($template !== '' && !isset($templates[$template]))) {
            http_response_code(422);
            echo json_encode(['message' => 'Enter a name, status, and valid feedback template.']);
            return;
        }

        $conn->beginTransaction();
        try {
            if ($id) {
                $stmt = $conn->prepare('SELECT name FROM task_types WHERE id = ? FOR UPDATE');
                $stmt->execute([$id]);
                $oldName = $stmt->fetchColumn();
                if ($oldName === false) throw new InvalidArgumentException('Task type no longer exists.');
                $stmt = $conn->prepare('SELECT template_key FROM task_type_feedback_templates WHERE task_type_id = ?');
                $stmt->execute([$id]);
                $oldTemplate = $stmt->fetchColumn() ?: $this->legacyTemplate($oldName, $id, $templates);
                $template = $template ?: $this->legacyTemplate($name, $id, $templates);
                if ($template !== $oldTemplate) {
                    $feedback = $conn->prepare('SELECT 1 FROM tasks t JOIN task_feedback f ON f.task_id = t.id WHERE t.task_type_id = ? LIMIT 1');
                    $feedback->execute([$id]);
                    if ($feedback->fetchColumn()) throw new InvalidArgumentException('This task type has saved feedback. Create a new task type to use a different template.');
                }
                $conn->prepare('UPDATE task_types SET name = ?, status = ? WHERE id = ?')->execute([$name, $status, $id]);
            } else {
                $conn->prepare('INSERT INTO task_types (name, status) VALUES (?, ?)')->execute([$name, $status]);
                $id = (int)$conn->lastInsertId();
            }
            if ($template === '') {
                $conn->prepare('DELETE FROM task_type_feedback_templates WHERE task_type_id = ?')->execute([$id]);
            } else {
                $conn->prepare('INSERT INTO task_type_feedback_templates (task_type_id, template_key) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE template_key = VALUES(template_key)')->execute([$id, $template]);
            }
            $conn->commit();
            echo json_encode(['success' => true]);
        } catch (InvalidArgumentException $error) {
            $conn->rollBack();
            http_response_code(422);
            echo json_encode(['message' => $error->getMessage()]);
        } catch (Throwable $error) {
            $conn->rollBack();
            throw $error;
        }
    }

    private function legacyTemplate(string $name, int $id, array $templates): string
    {
        $key = FeedbackEligibility::templateKey($name, $id);
        $key = match ($key) {
            'free counseling', 'free counseling call' => 'free counselling',
            'training' => 'training session',
            default => $key,
        };
        return isset($templates[$key]) ? $key : '';
    }
}
