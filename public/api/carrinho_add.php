<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/pre_bloqueio_aluno.php';
require_once __DIR__ . '/../../src/services/carrinho.php';
require_once __DIR__ . '/../../src/services/estoque.php';

checkAccess(['estudante', 'admin']);
$demonstracao = carrinhoDemonstracaoAtiva();
if ($_SESSION['auth_user']['perfil'] === 'admin' && !$demonstracao) {
    negarAcesso(403, 'Abra a visualização de estudante para usar o carrinho de demonstração.');
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    negarAcesso(405, 'Método indisponível.');
}

$csrf = $_SESSION['csrf_carrinho'] ?? '';
if ($csrf === '' || !hash_equals($csrf, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    negarAcesso(403, 'Atualize a página para editar o carrinho.');
}

$entrada = json_decode((string) file_get_contents('php://input'), true);
$acao = $entrada['acao'] ?? 'adicionar';
$id = filter_var($entrada['id_comp'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$quantidade = filter_var($entrada['quantidade'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
if (!$id || !in_array($acao, ['adicionar', 'atualizar', 'remover'], true)
    || ($acao !== 'remover' && $quantidade === false)) {
    negarAcesso(400, 'Item ou quantidade inválida.');
}

$usuario = (int) $_SESSION['auth_user']['id'];
$navegador = $demonstracao ? null : carrinhoNavegador();
try {
    $pdo = db();
    if (!$demonstracao) {
        carrinhoMigrarSessao($pdo, $usuario, $navegador);
        $pdo->beginTransaction();
        carrinhoBloquearConta($pdo, $usuario);
    }

    $salva = 0;
    if ($acao !== 'remover') {
        $bloqueio = aluno_pre_bloqueio_status($pdo, $usuario);
        if (!empty($bloqueio['pre_bloqueado'])) {
            throw new DomainException('Você está pré-bloqueado. Consulte suas notificações.', 403);
        }
        $stmt = $pdo->prepare('SELECT qtd_disponivel, qtd_max_user, status_atual, nivel_minimo FROM Componente WHERE id_comp = ?'
            . ($demonstracao ? '' : ' FOR UPDATE'));
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        if (!$item) {
            throw new DomainException('Item não encontrado.', 404);
        }

        $quantidades = $demonstracao ? ($_SESSION['carrinho_demonstracao'] ?? []) : carrinhoQuantidades($pdo, $usuario, $navegador);
        $atual = $quantidades[$id] ?? 0;
        if ($acao === 'atualizar' && $atual === 0) {
            throw new DomainException('Este item já saiu do seu carrinho. Atualize a página.', 409);
        }
        $disponivel = estoqueEmprestavel($item);
        if ($disponivel <= 0) {
            throw new DomainException('Este item está indisponível para empréstimo.', 409);
        }
        $limiteUsuario = (int) $item['qtd_max_user'];
        $maximo = $limiteUsuario > 0 ? min($limiteUsuario, $disponivel) : $disponivel;
        $salva = $acao === 'adicionar' ? $atual + $quantidade : $quantidade;
        if ($salva > $maximo) {
            throw new DomainException('Quantidade máxima disponível para este item: ' . $maximo . '.', 409);
        }
    }

    if ($demonstracao) {
        if ($salva === 0) {
            unset($_SESSION['carrinho_demonstracao'][$id]);
        } else {
            $_SESSION['carrinho_demonstracao'][$id] = $salva;
        }
    } else {
        if ($salva === 0) {
            $stmt = $pdo->prepare('DELETE FROM Carrinho_Item WHERE id_user = ? AND navegador = ? AND id_comp = ?');
            $stmt->execute([$usuario, $navegador, $id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO Carrinho_Item (id_user, navegador, id_comp, quantidade) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE quantidade = VALUES(quantidade)');
            $stmt->execute([$usuario, $navegador, $id, $salva]);
        }
        $pdo->commit();
    }
    echo json_encode(['ok' => true, 'quantidade' => $salva]);
} catch (Throwable $erro) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($erro instanceof DomainException) {
        negarAcesso($erro->getCode(), $erro->getMessage());
    }
    error_log('Carrinho: ' . $erro::class . ' (' . $erro->getCode() . ')');
    negarAcesso(503, 'Não foi possível salvar seu carrinho. Tente novamente.');
}
