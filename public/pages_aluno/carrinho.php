<?php
require_once '../includes/auth_check.php';
checkAccess(['estudante', 'admin']);

require_once '../../src/config/database.php';
require_once '../../src/services/pedidos_historico.php';
require_once '../../src/services/pedidos_limites.php';
require_once '../../src/services/carrinho.php';
require_once '../../src/services/estoque.php';
require_once '../../src/services/componente_descricao.php';
require_once '../../src/services/notificacoes.php';
require_once '../includes/pre_bloqueio_aluno.php';

header('Cache-Control: no-store');
$csrfCarrinho = $_SESSION['csrf_carrinho'] ??= bin2hex(random_bytes(32));
$usuarioEstudante = $_SESSION['auth_user']['perfil'] === 'estudante';
$navegadorCarrinho = $usuarioEstudante ? carrinhoNavegador() : null;
$hojeCalendario = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
$permitirTestePrazo = env('APP_ENV') === 'local';

/* ── Finalizar pedido (POST) ─────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'finalizar-pedido') {
    if (!is_string($_POST['csrf_carrinho'] ?? null) || !hash_equals($csrfCarrinho, $_POST['csrf_carrinho'])) {
        negarAcesso(403, 'Atualize a página antes de enviar o pedido.');
    }
    $id_usuario = (int) ($_SESSION['auth_user']['id'] ?? 0);
    try {
        $preBloqueio = aluno_pre_bloqueio_status(db(), $id_usuario);
    } catch (Throwable) {
        negarAcesso(503, 'Não foi possível verificar sua permissão para enviar o pedido. Tente novamente.');
    }
    if (($preBloqueio['pre_bloqueado'] ?? false) === true) {
        negarAcesso(403, 'Você está pré-bloqueado e não pode enviar novos pedidos.');
    }
    $payloadRaw = (string) ($_POST['cart_payload'] ?? '');
    $payloadArr = json_decode($payloadRaw, true);
    $campoPrazo = static fn (string $nome): string =>
        is_string($_POST[$nome] ?? null) ? trim($_POST[$nome]) : '';
    $prazoOpcao = $campoPrazo('prazo_devolucao_opcao');
    $prazoData = $campoPrazo('prazo_devolucao_data');
    $motivoPedido = $campoPrazo(array_key_exists('motivo_pedido', $_POST) ? 'motivo_pedido' : 'prazo_devolucao_detalhe');
    $motivoPedido = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $motivoPedido) ?? '';

    if ($id_usuario <= 0) {
        header('Location: ./carrinho.php?erro=usuario');
        exit;
    }

    if (!is_array($payloadArr) || empty($payloadArr)) {
        header('Location: ./carrinho.php?erro=itens');
        exit;
    }

    if (!in_array($prazoOpcao, ['1-3', '3-5', '3-7', '7+', 'calendario', 'teste'], true)
        || ($prazoOpcao === 'teste' && !$permitirTestePrazo)) {
        header('Location: ./carrinho.php?erro=prazo');
        exit;
    }

    if ($motivoPedido === '') {
        header('Location: ./carrinho.php?erro=motivo');
        exit;
    }

    $prazoDataFinal = null;
    $retiradaPrevista = null;
    $diasCalendario = null;
    if ($prazoOpcao === 'calendario') {
        $lerData = static function (string $valor) use ($hojeCalendario): ?DateTimeImmutable {
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $valor)) {
                return null;
            }
            $data = DateTimeImmutable::createFromFormat('!Y-m-d', $valor, $hojeCalendario->getTimezone());
            return $data && $data->format('Y-m-d') === $valor ? $data : null;
        };
        $inicio = $lerData($campoPrazo('prazo_retirada_data'));
        $fim = $lerData($prazoData);
        if ($inicio === null || $fim === null || $inicio < $hojeCalendario || $fim <= $inicio) {
            header('Location: ./carrinho.php?erro=prazo_data');
            exit;
        }
        $diasCalendario = $inicio->diff($fim)->days;
        if ($diasCalendario > 14 && $campoPrazo('prazo_longo_confirmado') !== '1') {
            header('Location: ./carrinho.php?erro=prazo_longo');
            exit;
        }
        $retiradaPrevista = $inicio->format('Y-m-d');
        $prazoDataFinal = $fim->format('Y-m-d');
    }
    if ($prazoOpcao === '7+') {
        if ($prazoData === '') {
            header('Location: ./carrinho.php?erro=prazo_data');
            exit;
        }

        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $prazoData);
        $prazoDataFinal = ($dt && $dt->format('Y-m-d') === $prazoData) ? $prazoData : null;
        if ($prazoDataFinal === null) {
            header('Location: ./carrinho.php?erro=prazo_data');
            exit;
        }

        $hoje = $hojeCalendario->format('Y-m-d');
        if ($prazoDataFinal < $hoje) {
            header('Location: ./carrinho.php?erro=prazo_data');
            exit;
        }
        $devolucao = new DateTimeImmutable($prazoDataFinal, $hojeCalendario->getTimezone());
        if ($hojeCalendario->diff($devolucao)->days > 14 && $campoPrazo('prazo_longo_confirmado') !== '1') {
            header('Location: ./carrinho.php?erro=prazo_longo');
            exit;
        }
    }

    $motivoPedido = mb_substr($motivoPedido, 0, 300, 'UTF-8');

    $itensPayload = [];
    foreach ($payloadArr as $row) {
        $id_comp = (int) ($row['id'] ?? 0);
        $quantidade = (int) ($row['quantidade'] ?? 0);
        if ($id_comp > 0 && $quantidade > 0) {
            if (!isset($itensPayload[$id_comp])) {
                $itensPayload[$id_comp] = ['id' => $id_comp, 'quantidade' => 0];
            }
            $itensPayload[$id_comp]['quantidade'] += $quantidade;
        }
    }

    if (empty($itensPayload)) {
        header('Location: ./carrinho.php?erro=itens');
        exit;
    }

    ksort($itensPayload);
    $quantidadesEnviadas = array_column($itensPayload, 'quantidade', 'id');

    try {
        $pdo = db();
        carrinhoMigrarSessao($pdo, $id_usuario, $navegadorCarrinho);

        $getCols = static function (PDO $pdo, string $table): array {
            $stmt = $pdo->prepare('
                SELECT COLUMN_NAME
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
            ');
            $stmt->execute(['table' => $table]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        };

        $pedidoCols = $getCols($pdo, 'Pedido');
        if (empty($pedidoCols)) {
            throw new RuntimeException('Tabela Pedido não encontrada.');
        }

        $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
            : (in_array('status', $pedidoCols, true) ? 'status' : null);
        $createdCol = in_array('data_criacao', $pedidoCols, true) ? 'data_criacao'
            : (in_array('data', $pedidoCols, true) ? 'data' : null);
        $updatedCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;
        $numeroCol = in_array('numero_pedido', $pedidoCols, true) ? 'numero_pedido' : null;
        $devolucaoPrevistaCol = in_array('data_devolucao_prevista', $pedidoCols, true) ? 'data_devolucao_prevista' : null;
        $retiradaPrevistaCol = in_array('data_retirada_prevista', $pedidoCols, true) ? 'data_retirada_prevista' : null;
        $obsLaboratoristaCol = in_array('obs_laboratorista', $pedidoCols, true) ? 'obs_laboratorista' : null;

        if ($statusCol === null || $createdCol === null || $obsLaboratoristaCol === null
            || ($prazoOpcao === 'calendario' && (!$retiradaPrevistaCol || !$devolucaoPrevistaCol))) {
            throw new RuntimeException('Colunas essenciais de Pedido não encontradas.');
        }

        $itemTable = null;
        $itemCols = [];

        foreach (['Item_Pedido', 'BemPedido'] as $candidate) {
            $cols = $getCols($pdo, $candidate);
            if (!empty($cols)) {
                $itemTable = $candidate;
                $itemCols = $cols;
                break;
            }
        }

        if ($itemTable === null) {
            throw new RuntimeException('Tabela de itens do pedido não encontrada.');
        }

        $itemPedidoCol = in_array('id_pedido', $itemCols, true) ? 'id_pedido' : null;
        $itemCompCol = in_array('id_comp', $itemCols, true) ? 'id_comp'
            : (in_array('id_componente', $itemCols, true) ? 'id_componente' : null);
        $itemQtdCol = in_array('qtd_solicitada', $itemCols, true) ? 'qtd_solicitada'
            : (in_array('quantidade', $itemCols, true) ? 'quantidade' : null);

        if ($itemPedidoCol === null || $itemCompCol === null || $itemQtdCol === null) {
            throw new RuntimeException('Colunas de itens do pedido incompatíveis.');
        }

        $ids = array_map(static fn(array $item): int => (int) $item['id'], $itensPayload);
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if (empty($ids)) {
            header('Location: ./carrinho.php?erro=itens');
            exit;
        }

        garantirTabelaPedidoHistorico($pdo);
        $pdo->beginTransaction();
        carrinhoBloquearConta($pdo, $id_usuario);
        if ($quantidadesEnviadas !== carrinhoQuantidades($pdo, $id_usuario, $navegadorCarrinho)) {
            throw new DomainException('carrinho_atualizado');
        }
        if (pedidoContarAtivos($pdo, $id_usuario, $statusCol) >= pedidoLimiteAtivos($pdo)) {
            throw new DomainException('pedidos_ativos');
        }

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmtLimites = $pdo->prepare("SELECT id_comp, qtd_disponivel, qtd_max_user, status_atual, nivel_minimo
            FROM Componente WHERE id_comp IN ({$ph}) ORDER BY id_comp FOR UPDATE");
        $stmtLimites->execute($ids);
        $rows = $stmtLimites->fetchAll();
        $componentes = [];
        foreach ($rows as $r) {
            $componentes[(int) $r['id_comp']] = $r;
        }

        foreach ($itensPayload as $item) {
            $idComp = (int) $item['id'];
            $qtd = (int) $item['quantidade'];
            $comp = $componentes[$idComp] ?? null;

            $estoque = $comp ? estoqueEmprestavel($comp) : 0;
            if ($estoque === 0) {
                throw new DomainException('indisponivel');
            }

            $maxUser = (int) ($comp['qtd_max_user'] ?? 0);
            $qtdMaxPermitida = $maxUser > 0 ? min($maxUser, $estoque) : $estoque;

            if ($qtd <= 0 || $qtd > $qtdMaxPermitida) {
                throw new DomainException('limite');
            }
        }

        $nextNumero = null;
        if ($numeroCol !== null) {
            $stmtNumero = $pdo->query("SELECT COALESCE(MAX({$numeroCol}), 0) + 1 AS prox FROM Pedido");
            $nextNumero = (int) ($stmtNumero->fetch()['prox'] ?? 1);
        }

        $pedidoFields = ['id_user', $statusCol, $createdCol];
        $pedidoValues = [':id_user', ':status', 'NOW()'];
        $paramsPedido = [
            'id_user' => $id_usuario,
            'status' => 'pendente',
        ];

        $prazoLabel = [
            '1-3' => '1 a 3 dias',
            '3-5' => '3 a 5 dias',
            '3-7' => '3 a 7 dias',
            '7+' => '7+ dias',
            'teste' => 'Teste (forçar atraso)',
        ][$prazoOpcao] ?? 'Não informado';
        if ($diasCalendario !== null) {
            $prazoLabel = $diasCalendario === 1 ? '1 dia' : $diasCalendario . ' dias';
        }

        $dataDevolucaoPrevista = null;
        if ($prazoOpcao === '1-3') {
            $dataDevolucaoPrevista = (new DateTimeImmutable('today +3 days'))->format('Y-m-d');
        } elseif ($prazoOpcao === '3-5') {
            $dataDevolucaoPrevista = (new DateTimeImmutable('today +5 days'))->format('Y-m-d');
        } elseif ($prazoOpcao === '3-7') {
            $dataDevolucaoPrevista = (new DateTimeImmutable('today +7 days'))->format('Y-m-d');
        } elseif (in_array($prazoOpcao, ['7+', 'calendario'], true)) {
            $dataDevolucaoPrevista = $prazoDataFinal;
        } elseif ($prazoOpcao === 'teste') {
            $dataDevolucaoPrevista = (new DateTimeImmutable('today -1 days'))->format('Y-m-d');
        }

        $obsPrazo = 'Prazo solicitado pelo estudante: ' . $prazoLabel;
        if ($prazoDataFinal !== null) {
            $obsPrazo .= '. Data proposta: ' . $prazoDataFinal;
        }
        $obsPrazo .= '. Motivo do pedido: ' . $motivoPedido;

        if ($numeroCol !== null) {
            $pedidoFields[] = $numeroCol;
            $pedidoValues[] = ':numero_pedido';
            $paramsPedido['numero_pedido'] = $nextNumero;
        }
        if ($updatedCol !== null) {
            $pedidoFields[] = $updatedCol;
            $pedidoValues[] = 'NOW()';
        }
        if ($retiradaPrevista !== null) {
            $pedidoFields[] = $retiradaPrevistaCol;
            $pedidoValues[] = ':data_retirada_prevista';
            $paramsPedido['data_retirada_prevista'] = $retiradaPrevista;
        }
        if ($devolucaoPrevistaCol !== null && $dataDevolucaoPrevista !== null) {
            $pedidoFields[] = $devolucaoPrevistaCol;
            $pedidoValues[] = ':data_devolucao_prevista';
            $paramsPedido['data_devolucao_prevista'] = $dataDevolucaoPrevista;
        }
        $pedidoFields[] = $obsLaboratoristaCol;
        $pedidoValues[] = ':obs_laboratorista';
        $paramsPedido['obs_laboratorista'] = $obsPrazo;

        $sqlPedido = sprintf(
            'INSERT INTO Pedido (%s) VALUES (%s)',
            implode(', ', $pedidoFields),
            implode(', ', $pedidoValues)
        );

        $stmtPedido = $pdo->prepare($sqlPedido);
        $stmtPedido->execute($paramsPedido);

        $id_pedido = (int) $pdo->lastInsertId();
        if ($id_pedido <= 0) {
            throw new RuntimeException('Falha ao criar pedido.');
        }

        $sqlItem = sprintf(
            'INSERT INTO %s (%s, %s, %s) VALUES (:id_pedido, :id_comp, :qtd)',
            $itemTable,
            $itemPedidoCol,
            $itemCompCol,
            $itemQtdCol
        );
        $stmtItem = $pdo->prepare($sqlItem);

        foreach ($itensPayload as $item) {
            $stmtItem->execute([
                'id_pedido' => $id_pedido,
                'id_comp' => (int) $item['id'],
                'qtd' => (int) $item['quantidade'],
            ]);
        }

        $descEnvio = 'Pedido enviado para análise do laboratório.';
        if ($retiradaPrevista !== null && $dataDevolucaoPrevista !== null) {
            $descEnvio .= ' Retirada solicitada em ' . date('d/m/Y', strtotime($retiradaPrevista))
                . ' e devolução até ' . date('d/m/Y', strtotime($dataDevolucaoPrevista)) . '.';
        } elseif ($dataDevolucaoPrevista !== null) {
            $descEnvio .= ' Devolução prevista até ' . date('d/m/Y', strtotime($dataDevolucaoPrevista)) . '.';
        }
        registrarHistoricoPedido(
            $pdo,
            $id_pedido,
            'enviado',
            $descEnvio,
            $id_usuario,
            (string) ($_SESSION['auth_user']['nome'] ?? ''),
            (string) ($_SESSION['auth_user']['perfil'] ?? 'estudante')
        );

        $nomeAluno = (string) ($_SESSION['auth_user']['nome'] ?? 'Um aluno');
        $numeroPedido = (int) ($nextNumero ?: $id_pedido);
        notificarLaboratoristasNovoPedido(
            $pdo, $id_pedido, 'Novo pedido #' . $numeroPedido,
            $nomeAluno . ' enviou um pedido para avaliação do laboratório.'
        );

        $pdo->prepare('DELETE FROM Carrinho_Item WHERE id_user = ? AND navegador = ?')->execute([$id_usuario, $navegadorCarrinho]);
        $pdo->commit();
        header('Location: ./carrinho.php?sucesso=1');
        exit;

    } catch (Throwable $falha) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $erroEnvio = $falha instanceof DomainException && in_array($falha->getMessage(), ['indisponivel', 'limite', 'carrinho_atualizado', 'pedidos_ativos'], true)
            ? $falha->getMessage() : 'finalizar';
        header('Location: ./carrinho.php?erro=' . $erroEnvio);
        exit;
    }
}

$page_title = 'Carrinho';
require_once '../includes/header.php';

/* ── Itens do carrinho da conta neste navegador ── */
$itens = [];
$db_ok = false;
$erro = (string) ($_GET['erro'] ?? '');
$sucesso = (string) ($_GET['sucesso'] ?? '');
$alunoPreBloqueado = false;
$motivoPreBloqueio = '';
$limiteAtivos = PEDIDOS_ATIVOS_PADRAO;

try {
    $pdo = db();
    $idUsuarioGet = (int) ($_SESSION['auth_user']['id'] ?? $_SESSION['auth_user']['id_user'] ?? 0);
    if ($idUsuarioGet > 0) {
        $statusPreBloqueio = aluno_pre_bloqueio_status($pdo, $idUsuarioGet);
        $alunoPreBloqueado = ($statusPreBloqueio['pre_bloqueado'] ?? false) === true;
        $motivoPreBloqueio = (string) ($statusPreBloqueio['motivo'] ?? '');
    }
    
    $quantidades = [];
    if ($usuarioEstudante) {
        $limiteAtivos = pedidoLimiteAtivos($pdo);
        carrinhoMigrarSessao($pdo, $idUsuarioGet, $navegadorCarrinho);
        $quantidades = carrinhoQuantidades($pdo, $idUsuarioGet, $navegadorCarrinho);
    } elseif (carrinhoDemonstracaoAtiva()) {
        $quantidades = $_SESSION['carrinho_demonstracao'] ?? [];
    }
    $componentes = [];
    if ($quantidades) {
        garantirColunaEspecificacoes($pdo);
        $ph = implode(',', array_fill(0, count($quantidades), '?'));
        $stmt = $pdo->prepare("SELECT c.id_comp, c.nome, c.descricao, c.especificacoes, c.imagem_url, c.qtd_disponivel, c.qtd_max_user,
            c.status_atual, c.nivel_minimo, cat.nome AS categoria
            FROM Componente c JOIN Categoria cat ON cat.id_cat = c.id_cat
            WHERE c.id_comp IN ({$ph}) ORDER BY c.id_comp");
        $stmt->execute(array_keys($quantidades));
        $componentes = $stmt->fetchAll();
    }
    foreach ($componentes as $comp) {
        $estoque = estoqueEmprestavel($comp);
        $maximo = (int) $comp['qtd_max_user'];
        $itens[] = [
            'id' => (int) $comp['id_comp'], 'nome' => $comp['nome'], 'descricao' => resumoDescricaoComponente($comp['descricao'] ?? '', $comp['especificacoes'] ?? '', 90),
            'imagem' => $comp['imagem_url'], 'categoria' => $comp['categoria'], 'quantidade' => $quantidades[(int) $comp['id_comp']],
            'qtd_max' => $maximo > 0 ? min($maximo, $estoque) : $estoque,
            'disponivel' => $estoque > 0,
        ];
    }
    $db_ok = true;
} catch (Throwable) {
    /* BD indisponível */
}

$historicoCalendario = [];
$historicoIndisponivel = false;
if ($db_ok) {
    try {
        $historico = $pdo->prepare('
            SELECT p.id_pedido, DATE(p.data_criacao) AS dia,
                   p.data_retirada_prevista, p.data_devolucao_prevista, c.nome
            FROM Pedido p
            LEFT JOIN Item_Pedido ip ON ip.id_pedido = p.id_pedido
            LEFT JOIN Componente c ON c.id_comp = ip.id_comp
            WHERE p.id_user = :id AND p.data_criacao >= :inicio
            ORDER BY p.data_criacao DESC, p.id_pedido DESC, c.nome
        ');
        $historico->execute(['id' => (int) $_SESSION['auth_user']['id'], 'inicio' => '2024-01-01']);
        foreach ($historico as $registro) {
            $dia = $registro['dia'];
            $pedido = (int) $registro['id_pedido'];
            $historicoCalendario[$dia][$pedido] ??= [
                'itens' => [],
                'retirada' => $registro['data_retirada_prevista'],
                'devolucao' => $registro['data_devolucao_prevista'],
            ];
            if ($registro['nome'] !== null) {
                $historicoCalendario[$dia][$pedido]['itens'][] = $registro['nome'];
            }
        }
    } catch (Throwable) {
        $historicoIndisponivel = true;
    }
}
?>

<link rel="stylesheet" href="../assets/css/calendario-pedidos.css?v=7">
<style>
    .cart-item-alerta {
        color: var(--texto-erro);
        font-size: .85rem;
        font-weight: 700;
        margin: 4px 0;
    }
    /* ══════════════════════════════════════════
       CONTEÚDO PRINCIPAL
    ══════════════════════════════════════════ */
    .main {
        padding: 40px 40px 120px;
        max-width: 1100px;
        margin: 0 auto;
    }

    /* ── Cabeçalho da página ──────────────── */
    .page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 40px;
    }

    .page-title {
        font-size: 3rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.1;
    }

    .btn-back {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        transition: background-color 0.15s;
        flex-shrink: 0;
    }

    .btn-back:hover { background-color: var(--bg-controle-hover); }

    .btn-back svg {
        width: 20px;
        height: 20px;
    }

    /* ── Lista de itens ───────────────────── */
    .cart-list {
        display: flex;
        flex-direction: column;
        gap: 16px;
        margin-bottom: 40px;
    }

    .cart-item {
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 16px;
        padding: 20px 24px;
        display: flex;
        align-items: center;
        gap: 20px;
    }

    .item-img {
        width: 100px;
        height: 100px;
        border-radius: 10px;
        object-fit: cover;
        flex-shrink: 0;
        background-color: var(--bg-midia);
    }

    .item-img-placeholder {
        width: 100px;
        height: 100px;
        border-radius: 10px;
        background-color: var(--bg-midia);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        color: var(--texto-placeholder);
    }

    .item-info {
        flex: 1;
        min-width: 0;
    }

    .item-categoria {
        font-size: 0.78rem;
        color: var(--texto-secundario);
        margin-bottom: 4px;
    }

    .item-nome {
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin-bottom: 4px;
    }

    .item-descricao {
        font-size: 0.82rem;
        color: var(--texto-suave);
        line-height: 1.4;
    }

    /* ── Controles de quantidade ──────────── */
    .item-controls {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
    }

    .qty-control {
        display: flex;
        align-items: center;
        border: 1px solid var(--borda-controle);
        border-radius: 10px;
        overflow: hidden;
    }

    .qty-btn {
        width: 40px;
        height: 40px;
        background: none;
        border: none;
        color: var(--texto-principal);
        font-size: 1.1rem;
        font-weight: 700;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: background-color 0.15s;
    }

    .qty-btn:hover { background-color: var(--bg-controle); }

    .qty-value {
        width: 44px;
        height: 40px;
        background-color: var(--bg-controle);
        border: none;
        border-left: 1px solid var(--borda-controle);
        border-right: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        font-size: 0.95rem;
        font-weight: 600;
        text-align: center;
        outline: none;
        -moz-appearance: textfield;
    }

    .qty-value::-webkit-inner-spin-button,
    .qty-value::-webkit-outer-spin-button { -webkit-appearance: none; }

    .btn-delete {
        width: 44px;
        height: 44px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: background-color 0.15s;
        flex-shrink: 0;
    }

    .btn-delete:hover { background-color: var(--bg-erro-hover); border-color: var(--borda-erro); }

    .btn-delete svg {
        width: 18px;
        height: 18px;
    }

    /* ── Carrinho vazio ───────────────────── */
    .cart-empty {
        text-align: center;
        padding: 60px 0;
        color: var(--texto-auxiliar);
    }

    .cart-empty svg {
        width: 64px;
        height: 64px;
        margin-bottom: 16px;
        color: var(--icone-vazio);
    }

    .cart-empty p {
        font-size: 1.1rem;
    }

    /* ── Botão enviar pedido ──────────────── */
    .btn-enviar {
        display: block;
        width: 100%;
        padding: 18px;
        background-color: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
        font-size: 1.1rem;
        font-weight: 700;
        border: none;
        border-radius: 14px;
        cursor: pointer;
        text-align: center;
        transition: background-color 0.15s;
        text-decoration: none;
    }

    .btn-enviar:hover { background-color: var(--bg-acao-primaria-hover); }

    .btn-enviar:disabled {
        opacity: 0.4;
        cursor: not-allowed;
    }

    .confirm-box {
        width: min(540px, calc(100% - 24px));
        max-height: calc(100dvh - 24px);
        overflow: auto;
        margin: auto;
        color: var(--texto-principal);
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-forte);
        border-radius: 16px;
        padding: 28px 26px;
    }

    .confirm-box::backdrop { background-color: var(--overlay-modal); }

    .confirm-title {
        font-size: 1.4rem;
        color: var(--texto-principal);
        margin-bottom: 6px;
    }

    .confirm-desc {
        color: var(--texto-suave);
        font-size: 0.9rem;
        margin-bottom: 16px;
    }

    .confirm-label {
        display: block;
        font-size: 0.84rem;
        color: var(--texto-medio);
        margin-bottom: 8px;
        font-weight: 600;
    }

    .confirm-textarea {
        width: 100%;
        background-color: var(--bg-campo-interno);
        color: var(--texto-principal);
        border: 1px solid var(--borda-controle);
        border-radius: 10px;
        padding: 11px 12px;
        font-family: inherit;
        font-size: 0.9rem;
        outline: none;
    }

    .confirm-textarea:focus-visible { outline: 2px solid var(--borda-foco); }

    .confirm-textarea {
        min-height: 64px;
        resize: none;
    }

    .confirm-hint {
        margin-top: 10px;
        font-size: 0.8rem;
        color: var(--texto-secundario);
    }

    .confirm-hint.error { color: var(--texto-erro); }

    .confirm-actions {
        margin-top: 18px;
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    .btn-confirm-cancel,
    .btn-confirm-submit {
        border-radius: 10px;
        font-family: inherit;
        font-size: 0.88rem;
        font-weight: 700;
        padding: 10px 16px;
        cursor: pointer;
    }

    .btn-confirm-cancel {
        background: transparent;
        color: var(--texto-suave);
        border: 1px solid var(--borda-controle);
    }

    .btn-confirm-cancel:hover { border-color: var(--borda-foco); color: var(--texto-principal); }

    .btn-confirm-submit {
        background: var(--bg-acao-primaria);
        color: var(--texto-acao-primaria);
        border: none;
    }

    .btn-confirm-submit:hover { background: var(--bg-acao-primaria-hover); }

    @media (max-width: 720px) {
        .main { padding: 24px 16px 64px; }
        .page-title { font-size: 2rem; }
        .page-header { margin-bottom: 20px; }

        .cart-item {
            display: grid;
            grid-template-columns: 76px minmax(0, 1fr);
            gap: 14px;
            padding: 16px;
            align-items: start;
        }

        .item-img,
        .item-img-placeholder {
            width: 76px;
            height: 76px;
        }

        .item-info {
            min-width: 0;
        }

        .item-controls {
            grid-column: 1 / -1;
            width: 100%;
            justify-content: space-between;
            padding-top: 12px;
            border-top: 1px solid var(--borda-sutil);
        }
    }
</style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="../index.php" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <form class="nav-search" action="../index.php" method="GET">
        <input
            type="text"
            name="q"
            placeholder="Pesquise por categoria, nome do item, etc."
            value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
        >
        <button type="submit" aria-label="Buscar">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2.5"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
        </button>
    </form>

    <div class="nav-actions">

        <a href="./verpedidos.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/>
                <line x1="3" y1="6" x2="21" y2="6"/>
                <path d="M16 10a4 4 0 0 1-8 0"/>
            </svg>
            Pedidos
        </a>

        <!-- Usuário + dropdown -->
        <div class="nav-user" id="navUser">
            <button class="nav-user-btn" onclick="toggleDropdown()" aria-haspopup="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <div class="greeting">
                    <span>Bem vindo,</span>
                    <strong><?= htmlspecialchars($usuario_nome) ?>!</strong>
                </div>
            </button>

            <div class="dropdown" role="menu">
                <?php require __DIR__ . '/../includes/menu_perfil.php'; ?>
                <?php require __DIR__ . '/../includes/menu_notificacoes.php'; ?>
                <a href="../logout.php" role="menuitem">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    Logout
                </a>
            </div>
        </div>

    </div>
</nav>

<script>
    function toggleDropdown() {
        document.getElementById('navUser').classList.toggle('open');
    }

    document.addEventListener('click', function (e) {
        const navUser = document.getElementById('navUser');
        if (!navUser.contains(e.target)) navUser.classList.remove('open');
    });
</script>

<!-- ══════════════════ CONTEÚDO ══════════════════ -->
<main class="main">

    <?php if ($sucesso === '1'): ?>
    <div style="background-color:var(--bg-sucesso-sutil);border:1px solid var(--borda-sucesso);border-radius:12px;padding:14px 18px;color:var(--texto-sucesso);margin-bottom:18px;">
        Pedido enviado com sucesso! O laboratorista já pode visualizar e avaliar sua solicitação.
    </div>
    <?php endif; ?>

    <?php if ($erro !== ''): ?>
    <div style="background-color:var(--bg-erro-sutil);border:1px solid var(--borda-erro);border-radius:12px;padding:14px 18px;color:var(--texto-erro);margin-bottom:18px;">
        <?php
            if ($erro === 'usuario') {
                echo 'Não foi possível identificar o usuário logado.';
            } elseif ($erro === 'itens') {
                echo 'Seu carrinho não possui itens válidos para envio.';
            } elseif ($erro === 'limite') {
                echo 'Um ou mais itens ultrapassam o limite permitido por usuário ou o estoque disponível.';
            } elseif ($erro === 'indisponivel') {
                echo 'Um ou mais itens ficaram indisponíveis para empréstimo.';
            } elseif ($erro === 'pedidos_ativos') {
                echo 'Você atingiu o limite de ' . $limiteAtivos . ' pedidos ativos. O carrinho foi salvo. Envie quando liberar uma vaga.';
            } elseif ($erro === 'carrinho_atualizado') {
                echo 'Seu carrinho mudou. Confira os itens e envie novamente.';
            } elseif ($erro === 'prazo') {
                echo 'Selecione um prazo de devolução válido antes de enviar o pedido.';
            } elseif ($erro === 'motivo' || $erro === 'prazo_detalhe') {
                echo 'Informe por que você deseja fazer este pedido.';
            } elseif ($erro === 'prazo_data') {
                echo 'Confira as datas. A retirada começa hoje ou depois, e a devolução deve ser posterior.';
            } elseif ($erro === 'prazo_longo') {
                echo 'Confirme o aviso para solicitar mais de duas semanas.';
            } else {
                echo 'Não foi possível finalizar o pedido agora. Tente novamente em instantes.';
            }
        ?>
    </div>
    <?php endif; ?>

    <?php if ($alunoPreBloqueado): ?>
    <div style="background-color:var(--bg-erro-card);border:1px solid var(--borda-erro);border-radius:14px;padding:14px 18px;color:var(--texto-erro);font-size:0.9rem;margin-bottom:20px;">
        <?= htmlspecialchars($motivoPreBloqueio !== '' ? $motivoPreBloqueio : 'Você está pré-bloqueado e não pode enviar novos pedidos.') ?>
    </div>
    <?php endif; ?>

    <!-- Cabeçalho -->
    <div class="page-header">
        <h1 class="page-title">Seu carrinho de itens</h1>
        <a href="javascript:history.back()" class="btn-back" aria-label="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <?php if ($db_ok): ?>
        <button type="button" class="btn-confirm-cancel calendario-historico-abrir" id="abrirHistoricoCalendario">Histórico no calendário</button>
    <?php endif; ?>

    <!-- Lista de itens -->
    <?php if (!$db_ok): ?>
    <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-erro-sutil); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave);">
        <h2 style="color: var(--cor-erro); margin-bottom: 8px;">Banco de dados indisponível</h2>
        <p>Não foi possível carregar o carrinho. Verifique a conexão com o MySQL.</p>
    </div>
    <?php elseif (empty($itens)): ?>
    <div class="cart-empty">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
        </svg>
        <p>Seu carrinho está vazio.</p>
    </div>
    <?php else: ?>
    <p id="cartFeedback" class="cart-item-alerta" role="status" hidden></p>
    <div class="cart-list" id="cartList">
        <?php foreach ($itens as $item): ?>
        <div class="cart-item" id="item-<?= (int)$item['id'] ?>" data-disponivel="<?= $item['disponivel'] ? '1' : '0' ?>">

            <?php $cartImgUrl = resolverUrlImagem($item['imagem'] ?? ''); ?>
            <?php if ($cartImgUrl !== ''): ?>
                <img src="<?= htmlspecialchars($cartImgUrl) ?>" alt="<?= htmlspecialchars($item['nome']) ?>" class="item-img" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <div class="item-img-placeholder" style="display:none;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="18" height="18" rx="2"/>
                        <circle cx="8.5" cy="8.5" r="1.5"/>
                        <polyline points="21 15 16 10 5 21"/>
                    </svg>
                </div>
            <?php else: ?>
                <div class="item-img-placeholder">
                    <svg xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="18" height="18" rx="2"/>
                        <circle cx="8.5" cy="8.5" r="1.5"/>
                        <polyline points="21 15 16 10 5 21"/>
                    </svg>
                </div>
            <?php endif; ?>

            <div class="item-info">
                <p class="item-categoria"><?= htmlspecialchars($item['categoria']) ?></p>
                <p class="item-nome"><?= htmlspecialchars($item['nome']) ?></p>
                <?php if (!$item['disponivel']): ?>
                    <p class="cart-item-alerta">Indisponível</p>
                <?php elseif ($item['quantidade'] > $item['qtd_max']): ?>
                    <p class="cart-item-alerta" id="cart-qtd-alerta-<?= (int)$item['id'] ?>">Reduza para até <?= (int)$item['qtd_max'] ?> un.</p>
                <?php endif; ?>
                <p class="item-descricao"><?= htmlspecialchars($item['descricao']) ?></p>
            </div>

            <div class="item-controls">
                <?php if ($item['disponivel']): ?>
                <div class="qty-control">
                    <button class="qty-btn" onclick="alterarQtd(<?= (int)$item['id'] ?>, -1)" aria-label="Diminuir">-</button>
                    <input
                        type="number"
                        class="qty-value"
                        id="qty-<?= (int)$item['id'] ?>"
                        value="<?= (int)$item['quantidade'] ?>"
                        data-salva="<?= (int)$item['quantidade'] ?>"
                        min="1"
                        max="<?= (int)$item['qtd_max'] ?>"
                        onchange="validarQtd(<?= (int)$item['id'] ?>)"
                        aria-label="Quantidade"
                    >
                    <button class="qty-btn" onclick="alterarQtd(<?= (int)$item['id'] ?>, +1)" aria-label="Aumentar">+</button>
                </div>
                <?php else: ?>
                    <input type="hidden" id="qty-<?= (int)$item['id'] ?>" value="<?= (int)$item['quantidade'] ?>">
                    <span><?= (int)$item['quantidade'] ?> un.</span>
                <?php endif; ?>

                <button class="btn-delete" onclick="removerItem(<?= (int)$item['id'] ?>)" aria-label="Remover item">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="3 6 5 6 21 6"/>
                        <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                        <path d="M10 11v6"/><path d="M14 11v6"/>
                        <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>
                    </svg>
                </button>
            </div>

        </div>
        <?php endforeach; ?>
    </div>

    <!-- Botão enviar -->
    <?php $temIndisponivel = in_array(false, array_column($itens, 'disponivel'), true); ?>
    <button type="button" class="btn-enviar" id="btnEnviar" data-bloqueado="<?= $alunoPreBloqueado ? '1' : '0' ?>"
        <?= $alunoPreBloqueado || $temIndisponivel ? 'disabled' : '' ?>>
        <?= $alunoPreBloqueado ? 'Bloqueado para novos pedidos' : 'Finalizar pedido' ?>
    </button>
    <?php if ($temIndisponivel): ?>
        <p id="cartAvisoIndisponivel" class="cart-item-alerta">Remova os itens indisponíveis para continuar.</p>
    <?php endif; ?>

    <form method="POST" action="./carrinho.php" id="formEnviarPedido" style="display:none;">
        <input type="hidden" name="action" value="finalizar-pedido">
        <input type="hidden" name="csrf_carrinho" value="<?= htmlspecialchars($csrfCarrinho) ?>">
        <input type="hidden" name="cart_payload" id="cartPayloadInput" value="">
        <input type="hidden" name="prazo_devolucao_opcao" id="prazoDevolucaoInput" value="">
        <input type="hidden" name="prazo_retirada_data" id="prazoRetiradaInput" value="">
        <input type="hidden" name="prazo_devolucao_data" id="prazoDataInput" value="">
        <input type="hidden" name="motivo_pedido" id="motivoPedidoInput" value="">
        <input type="hidden" name="prazo_longo_confirmado" id="prazoLongoInput" value="">
    </form>
    <?php endif; ?>

    <?php require __DIR__ . '/../includes/calendario_pedidos.php'; ?>

</main>

<script>
    const csrfCarrinho = <?= json_encode($csrfCarrinho) ?>;
    const operacoesCarrinho = new Set();

    async function salvarCarrinho(id, acao, quantidade) {
        const linha = document.getElementById('item-' + id);
        const botaoEnviar = document.getElementById('btnEnviar');
        const feedback = document.getElementById('cartFeedback');
        if (!linha || operacoesCarrinho.has(id)) return;

        operacoesCarrinho.add(id);
        const controles = [...linha.querySelectorAll('button, input:not([type=hidden])')];
        controles.forEach(el => { el.disabled = true; });
        botaoEnviar.disabled = true;
        feedback.hidden = true;
        try {
            const resposta = await fetch('../api/carrinho_add.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfCarrinho },
                body: JSON.stringify({ id_comp: id, acao, quantidade }),
            });
            const dados = await resposta.json();
            if (!resposta.ok || !dados.ok) {
                throw new Error(dados.mensagem || 'Não foi possível salvar o carrinho.');
            }
            if (acao === 'remover') {
                linha.remove();
                if (!document.querySelector('#cartList .cart-item')) {
                    window.location.reload();
                    return;
                }
            } else {
                const input = document.getElementById('qty-' + id);
                input.value = dados.quantidade;
                input.dataset.salva = dados.quantidade;
                document.getElementById('cart-qtd-alerta-' + id)?.remove();
            }
        } catch (erro) {
            const input = document.getElementById('qty-' + id);
            if (input?.dataset.salva) input.value = input.dataset.salva;
            feedback.textContent = erro.message === 'Failed to fetch' ? 'Não foi possível salvar o carrinho.' : erro.message;
            feedback.hidden = false;
        } finally {
            operacoesCarrinho.delete(id);
            controles.forEach(el => { el.disabled = false; });
            atualizarEnvioCarrinho();
        }
    }

    function atualizarEnvioCarrinho() {
        const botao = document.getElementById('btnEnviar');
        const existeIndisponivel = !!document.querySelector('#cartList [data-disponivel="0"]');
        const aviso = document.getElementById('cartAvisoIndisponivel');
        if (aviso) aviso.hidden = !existeIndisponivel;
        botao.disabled = operacoesCarrinho.size > 0 || botao.dataset.bloqueado === '1'
            || !document.querySelector('#cartList .cart-item') || existeIndisponivel;
    }

    function alterarQtd(id, delta) {
        const input = document.getElementById('qty-' + id);
        validarQtd(id, (parseInt(input.value, 10) || 1) + delta);
    }

    function validarQtd(id, valor) {
        const input = document.getElementById('qty-' + id);
        const maximo = Math.max(1, parseInt(input.max, 10) || 1);
        const quantidade = Math.min(maximo, Math.max(1, valor ?? (parseInt(input.value, 10) || 1)));
        input.value = quantidade;
        if (quantidade !== Number(input.dataset.salva)) salvarCarrinho(id, 'atualizar', quantidade);
    }

    function removerItem(id) {
        salvarCarrinho(id, 'remover');
    }

    function coletarPayloadCarrinho() {
        const lista = document.getElementById('cartList');
        if (!lista || operacoesCarrinho.size > 0) return [];

        const payload = [];
        lista.querySelectorAll('.cart-item').forEach(function (itemEl) {
            const idStr = itemEl.id.replace('item-', '');
            const id = parseInt(idStr, 10);
            const qtyInput = document.getElementById('qty-' + id);
            const quantidade = Math.max(1, parseInt(qtyInput ? qtyInput.value : '1', 10) || 1);

            if (Number.isInteger(id) && id > 0) {
                payload.push({ id: id, quantidade: quantidade });
            }
        });

        return payload;
    }

</script>
<script src="../assets/js/calendario-pedidos.js?v=7" defer></script>

</body>
</html>
