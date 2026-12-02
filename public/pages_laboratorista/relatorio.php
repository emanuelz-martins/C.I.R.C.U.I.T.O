<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
checkAccess('laboratorista');

require __DIR__ . '/../../src/controllers/relatorios.php';
