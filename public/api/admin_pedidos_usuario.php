<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

require_once '../../src/config/database.php';

header('Content-Type: application/json');

$id_user = (int) ($_GET['id_user'] ?? 0);

if (!$id_user) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'ID inválido']);
    exit;
}

try {
    $pdo = db();

    $stmtUser = $pdo->prepare('SELECT id_user, nome, tipo_perfil FROM Usuario WHERE id_user = ?');
    $stmtUser->execute([$id_user]);
    $usuario = $stmtUser->fetch(PDO::FETCH_ASSOC);

    if (!$usuario) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Usuário não encontrado']);
        exit;
    }

    // Estudante: pedidos que fez. Laboratorista: pedidos sob sua responsabilidade.
    $ehLaboratorista = $usuario['tipo_perfil'] === 'laboratorista';
    $colunaUsuario = $ehLaboratorista ? 'p.id_laboratorista_responsavel' : 'p.id_user';
    $stmt = $pdo->prepare('
        SELECT p.id_pedido, p.status, p.data_criacao,
               p.data_devolucao_prevista, p.data_devolucao_real,
               COALESCE(NULLIF(p.nome_laboratorista_responsavel, \'\'), lab.nome) AS nome_laboratorista_responsavel,
               aluno.nome AS nome_aluno,
               (SELECT COUNT(*) FROM Item_Pedido ip WHERE ip.id_pedido = p.id_pedido) AS total_itens
        FROM Pedido p
        LEFT JOIN Usuario aluno ON aluno.id_user = p.id_user
        LEFT JOIN Usuario lab ON lab.id_user = p.id_laboratorista_responsavel
        WHERE ' . $colunaUsuario . ' = ?
        ORDER BY p.data_criacao DESC, p.id_pedido DESC
    ');
    $stmt->execute([$id_user]);
    $pedidos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $entregues = [];
    try {
        $stmtRel = $pdo->prepare("
            SELECT DISTINCT rp.id_pedido
            FROM Relatorio_Pedido rp
            JOIN Relatorio r ON r.id_relatorio = rp.id_relatorio
            JOIN Pedido p ON p.id_pedido = rp.id_pedido
            WHERE r.enviado_em IS NOT NULL AND {$colunaUsuario} = ?
        ");
        $stmtRel->execute([$id_user]);
        $entregues = array_fill_keys($stmtRel->fetchAll(PDO::FETCH_COLUMN), true);
    } catch (PDOException $erro) {
        if ($erro->getCode() !== '42S02') {
            throw $erro;
        }
        // Bancos anteriores ao módulo ainda podem consultar os pedidos.
    }

    foreach ($pedidos as &$ped) {
        $ped['tem_relatorio'] = isset($entregues[$ped['id_pedido']]);
    }
    unset($ped);

    echo json_encode(['ok' => true, 'usuario' => $usuario, 'pedidos' => $pedidos]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno']);
}
