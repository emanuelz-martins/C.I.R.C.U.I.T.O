<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

negarAcesso(410, 'Esta página foi descontinuada. Utilize Controlar itens ou Dados de Pedidos.');
