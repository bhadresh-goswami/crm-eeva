<?php

require_once __DIR__ . '/../services/AdminReporting.php';

final class AdminReportingController
{
    public function handle(bool $filtersOnly): void
    {
        try {
            $reports = new AdminReporting((new Database())->connect());
            $data = $filtersOnly ? $reports->filters() : $reports->read((string)($_GET['report'] ?? 'tasks'), $_GET);
            echo json_encode(['data' => $data], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (InvalidArgumentException $error) {
            http_response_code(422);
            echo json_encode(['message' => $error->getMessage()]);
        } catch (Throwable $error) {
            LoggerService::logError('Admin report failed', ['error' => $error->getMessage()]);
            http_response_code(500);
            echo json_encode(['message' => 'Unable to load the admin report.']);
        }
    }
}
