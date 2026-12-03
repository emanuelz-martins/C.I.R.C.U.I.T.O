<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode(['ok' => false, 'erro' => 'O fluxo Notificar Lab. nos pedidos foi descontinuado.'], JSON_UNESCAPED_UNICODE);
