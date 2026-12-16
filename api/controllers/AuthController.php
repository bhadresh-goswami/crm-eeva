<?php

require_once dirname(__DIR__) . "/config/database.php";
require_once dirname(__DIR__) . "/utils/jwt.php";
require_once dirname(__DIR__) . "/middleware/auth.php";
require_once dirname(__DIR__) . "/services/LoggerService.php";
require_once dirname(__DIR__) . "/services/EmailService.php";

class AuthController {

    // ================= LOGIN =================
    public function login() {

        $data = json_decode(file_get_contents("php://input"));

        if (!isset($data->email) || !isset($data->password)) {
            http_response_code(400);
            echo json_encode(["error" => "Email and Password required"]);
            return;
        }

        try {
            $db = new Database();
            $conn = $db->connect();

            // 🔥 JOIN ROLE TABLE
            $stmt = $conn->prepare("
                SELECT u.*, r.name as role
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE u.email = ? AND u.status = 'active'
            ");
            $stmt->execute([$data->email]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                http_response_code(401);
                echo json_encode(["error" => "User not found"]);
                return;
            }

            if (!password_verify($data->password, $user['password'])) {
                http_response_code(401);
                echo json_encode(["error" => "Invalid password"]);
                return;
            }

            $user_id = $user['id'];

            // 🔥 CHECK EXISTING SESSION (TODAY)
            $stmt = $conn->prepare("
                SELECT * FROM user_sessions 
                WHERE user_id=? AND created_date=CURDATE()
                ORDER BY id DESC LIMIT 1
            ");
            $stmt->execute([$user_id]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$session) {
                // 🔥 CREATE SESSION ONLY ONCE PER DAY
                $stmt = $conn->prepare("
                    INSERT INTO user_sessions (user_id, login_time, status, created_date)
                    VALUES (?, NOW(), 'logged_in', CURDATE())
                ");
                $stmt->execute([$user_id]);
            } elseif ($session['status'] !== 'logged_in') {
                $stmt = $conn->prepare("
                    UPDATE user_sessions
                    SET break_out_time = CASE WHEN status = 'break' THEN NOW() ELSE break_out_time END,
                        status = 'logged_in', logout_time = NULL
                    WHERE id = ?
                ");
                $stmt->execute([$session['id']]);
            }

            // 🔐 TOKEN
            $jwt = new JWTHandler();
            $token = $jwt->generateToken($user);

            // Authentication and session creation are complete. This best-effort
            // delivery must never change the successful login response.
            if (strtolower((string)$user['role']) === 'technical expert') {
                try {
                    $yesterday = (new DateTime('yesterday', new DateTimeZone('America/New_York')))->format('Y-m-d');
                    EmailService::sendDailyReportForUser((int)$user['id'], $yesterday);
                } catch (Throwable $reportError) {
                    LoggerService::logError('Post-login daily report attempt failed', [
                        'timestamp' => gmdate('c'),
                        'email_type' => 'technical_expert_daily_report',
                        'recipient_count' => 3,
                        'user_id' => (int)$user['id'],
                        'report_date' => $yesterday,
                        'error' => $reportError->getMessage(),
                    ]);
                }
            }

            echo json_encode([
                "status" => "success",
                "token" => $token,
                "user" => [
                    "id" => $user['id'],
                    "name" => $user['name'],
                    "email" => $user['email'],
                    "role" => $user['role']
                ]
            ]);

        } catch (Exception $e) {
            LoggerService::logError('Auth login failed', [
                'email' => isset($data->email) ? (string)$data->email : null,
                'error' => $e->getMessage(),
            ]);
            http_response_code(500);
            echo json_encode([
                "success" => false,
                "message" => "Something went wrong. Please try again."
            ]);
        }
    }


    public function breakIn() {
        $this->updateBreakStatus('break');
    }

    public function breakOut() {
        $this->updateBreakStatus('logged_in');
    }

    private function updateBreakStatus(string $targetStatus): void {
        $user = authenticate();
        $userId = (int)($user['id'] ?? 0);

        $db = new Database();
        $conn = $db->connect();
        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare("
                SELECT id, status FROM user_sessions
                WHERE user_id = ? AND created_date = CURDATE()
                ORDER BY id DESC LIMIT 1 FOR UPDATE
            ");
            $stmt->execute([$userId]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$session || !in_array($session['status'], ['logged_in', 'break'], true)) {
                $conn->rollBack();
                http_response_code(409);
                echo json_encode(['message' => 'No active session for today. Please sign in again.']);
                return;
            }

            if ($session['status'] !== $targetStatus) {
                $sql = $targetStatus === 'break'
                    ? "UPDATE user_sessions SET break_in_time = NOW(), break_out_time = NULL, status = 'break' WHERE id = ?"
                    : "UPDATE user_sessions SET break_out_time = NOW(), status = 'logged_in' WHERE id = ?";
                $conn->prepare($sql)->execute([$session['id']]);
            }

            $conn->commit();
            echo json_encode(['status' => $targetStatus]);
        } catch (Throwable $error) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $error;
        }
    }

    // ================= LOGOUT =================
    public function logout() {
        try {
            $user = authenticate();

            $db = new Database();
            $conn = $db->connect();

            $stmt = $conn->prepare("
                UPDATE user_sessions
                SET logout_time = NOW(), status='logged_out'
                WHERE user_id=? AND created_date=CURDATE()
            ");

            $stmt->execute([(int)($user['id'] ?? 0)]);
        } catch (Throwable $e) {
            LoggerService::logWarning('Logout operation fallback', [
                'error' => $e->getMessage(),
            ]);
        }

        echo json_encode([
            "success" => true,
            "message" => "Logged out successfully"
        ]);
    }
}
