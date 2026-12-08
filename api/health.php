<?php
declare(strict_types=1);

require __DIR__ . '/../shared/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
try {
    q_val('SELECT 1');
    echo json_encode(['ok' => true, 'module' => 'syllabus']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}
