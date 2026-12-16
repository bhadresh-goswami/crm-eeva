<?php
require_once __DIR__.'/../services/ReportWindow.php';
foreach ([
    '2026-12-17T03:59:59Z'=>['2026-09-16','2026-12-16'],
    '2026-12-17T05:00:00Z'=>['2026-09-17','2026-12-17'],
    '2024-05-31T04:00:00Z'=>['2024-02-29','2024-05-31'],
    '2026-05-31T04:00:00Z'=>['2026-02-28','2026-05-31'],
    '2026-01-01T12:00:00Z'=>['2025-10-01','2026-01-01'],
] as $time=>$expected) {
    if (ReportWindow::dates(new DateTimeImmutable($time)) !== $expected) {
        throw new RuntimeException("Unexpected Eastern reporting window for $time");
    }
}
echo "Report window tests passed\n";
