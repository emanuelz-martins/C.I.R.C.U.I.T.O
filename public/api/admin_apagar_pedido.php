<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);
exigirMetodoPost();
exigirCsrfGeral();

require_once '../../src/config/database.php';
require_once '../../src/services/auditoria_admin.php';
require_once '../../src/services/estoque.php';

header('Content-Type: application/json');

$id_pedido = (int) ($_POST['id_pedido'] ?? 0);

if (!$id_pedido) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'ID inválido']);
    exit;
}

try {
    $pdo = db();
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT p.id_pedido, p.id_user, p.status, p.data_devolucao_real, u.nome AS nome_usuario
         FROM Pedido p
         LEFT JOIN Usuario u ON u.id_user = p.id_user
         WHERE p.id_pedido = ?
         FOR UPDATE'
    );
    $stmt->execute([$id_pedido]);
    $pedidoRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pedidoRow) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Pedido não encontrado']);
        exit;
    }

    /* Se o pedido já havia descontado estoque e ainda não foi devolvido, restaura as unidades ao componente */
    $statusPedido = (string) ($pedidoRow['status'] ?? '');
    $statusComEstoqueRetido = [
        'aprovado',
        'em-separacao',
        'pronto-para-retirada',
        'em-andamento',
        'em-atraso',
        'renovacao-solicitada',
    ];
    if (in_array($statusPedido, $statusComEstoqueRetido, true) && empty($pedidoRow['data_devolucao_real'])) {
        $colsIp = $pdo->query("SHOW COLUMNS FROM Item_Pedido")->fetchAll(PDO::FETCH_COLUMN);
        $qtdColSql = in_array('qtd_aprovada', $colsIp, true)
            ? 'COALESCE(qtd_aprovada, qtd_solicitada)'
            : 'qtd_solicitada';
        $stmtItens = $pdo->prepare(
            "SELECT id_comp, SUM({$qtdColSql}) AS qtd
             FROM Item_Pedido
             WHERE id_pedido = ?
             GROUP BY id_comp
             ORDER BY id_comp"
        );
        $stmtItens->execute([$id_pedido]);
        $itensRestaurar = $stmtItens->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($itensRestaurar)) {
            $stmtLockComp = $pdo->prepare(
                'SELECT qtd_disponivel, COALESCE(nivel_minimo, 0) AS nivel_minimo, status_atual
                 FROM Componente
                 WHERE id_comp = :id
                 FOR UPDATE'
            );
            $stmtUpdComp = $pdo->prepare(
                'UPDATE Componente
                 SET qtd_disponivel = :saldo, status_atual = :status_atual
                 WHERE id_comp = :id'
            );
            foreach ($itensRestaurar as $it) {
                $idComp = (int) ($it['id_comp'] ?? 0);
                $qtdAdd = (int) ($it['qtd'] ?? 0);
                if ($idComp <= 0 || $qtdAdd <= 0) {
                    continue;
                }
                $stmtLockComp->execute(['id' => $idComp]);
                $compAtual = $stmtLockComp->fetch(PDO::FETCH_ASSOC);
                if (!$compAtual) {
                    continue;
                }
                $novoSaldo = (int) $compAtual['qtd_disponivel'] + $qtdAdd;
                $statusComp = (string) ($compAtual['status_atual'] ?? 'disponivel');
                $novoStatus = in_array($statusComp, ['manutencao', 'em-manutencao', 'em_manutencao'], true)
                    ? $statusComp
                    : estoqueSituacao($novoSaldo, (int) $compAtual['nivel_minimo']);
                $stmtUpdComp->execute([
                    'saldo' => $novoSaldo,
                    'status_atual' => $novoStatus,
                    'id' => $idComp,
                ]);
            }
        }
    }

    /* Remover notificações vinculadas */
    try {
        $pdo->prepare('DELETE FROM Notificacao WHERE id_pedido = ?')->execute([$id_pedido]);
    } catch (Throwable) {}

    /* Remover chat vinculado */
    try {
        $stmtChat = $pdo->prepare('SELECT id_chat FROM Pedido_Chat WHERE id_pedido = ?');
        $stmtChat->execute([$id_pedido]);
        $chats = $stmtChat->fetchAll(PDO::FETCH_COLUMN);
        foreach ($chats as $chatId) {
            $pdo->prepare('DELETE FROM Pedido_Chat_Mensagem WHERE id_chat = ?')->execute([$chatId]);
        }
        $pdo->prepare('DELETE FROM Pedido_Chat WHERE id_pedido = ?')->execute([$id_pedido]);
    } catch (Throwable) {}

    /* Remover notas de atraso vinculadas */
    try {
        $stmtNotas = $pdo->prepare('SELECT id_nota FROM Pedido_Atraso_Nota WHERE id_pedido = ?');
        $stmtNotas->execute([$id_pedido]);
        $notas = $stmtNotas->fetchAll(PDO::FETCH_COLUMN);
        foreach ($notas as $notaId) {
            $pdo->prepare('DELETE FROM Pedido_Atraso_Mensagem WHERE id_nota = ?')->execute([$notaId]);
        }
        $pdo->prepare('DELETE FROM Pedido_Atraso_Nota WHERE id_pedido = ?')->execute([$id_pedido]);
    } catch (Throwable) {}

    /* Apagar pedido (cascata: Item_Pedido, Ocorrencia, Renovacao) */
    $pdo->prepare('DELETE FROM Pedido WHERE id_pedido = ?')->execute([$id_pedido]);
    $pdo->commit();

    registrarAuditoriaAdmin(
        $pdo,
        (int) ($_SESSION['auth_user']['id'] ?? 0),
        'pedido_apagado',
        'Pedido',
        [
            'id_pedido' => $id_pedido,
            'id_usuario' => (int) ($pedidoRow['id_user'] ?? 0),
            'nome_usuario' => (string) ($pedidoRow['nome_usuario'] ?? ''),
        ]
    );

    echo json_encode(['ok' => true]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno ao apagar pedido']);
}
