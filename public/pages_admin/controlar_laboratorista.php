<?php
require_once __DIR__ . '/../includes/auth_check.php';
checkAccess(['admin']);
header('Location: gerenciar_usuarios.php?perfis[]=laboratorista');
exit;
