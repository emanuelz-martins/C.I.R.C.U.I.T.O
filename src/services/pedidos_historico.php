<?php
declare(strict_types=1);

/**
 * Padronização de status, resumo de itens e linha do tempo (Pedido_Historico) dos pedidos.
 */

function pedidoNormalizarStatus(string $status): string
{
    $status = strtolower(trim($status));
    return $status === 'pendente' || $status === '' ? 'enviado' : $status;
}

/**
 * Mapa único de rótulos e classes de cor (padrão do menu Meus pedidos),
 * respeitando os rótulos específicos de cada perfil sem alterar os códigos internos.
 * @return array{status:string,label:string,class:string}
 */
function pedidoStatusInfo(string $status, string $perfil = 'estudante'): array
{
    $raw = strtolower(trim($status));
    $labelAndamento = match ($perfil) {
        'laboratorista' => 'Aguardando devolução',
        'admin'         => 'Aguardando devolução',
        default         => 'Devolução pendente',
    };

    $mapa = [
        'pendente'             => ['status' => 'enviado',              'label' => 'Enviado',              'class' => 'enviado'],
        'enviado'              => ['status' => 'enviado',              'label' => 'Enviado',              'class' => 'enviado'],
        'em-separacao'         => ['status' => 'em-separacao',         'label' => 'Em separação',         'class' => 'em-separacao'],
        'pronto-para-retirada' => ['status' => 'pronto-para-retirada', 'label' => 'Pronto para retirada', 'class' => 'pronto-para-retirada'],
        'em-andamento'         => ['status' => 'em-andamento',         'label' => $labelAndamento,        'class' => 'em-andamento'],
        'renovacao-solicitada' => ['status' => 'renovacao-solicitada', 'label' => 'Renovação solicitada', 'class' => 'pronto-para-retirada'],
        'em-atraso'            => ['status' => 'em-atraso',            'label' => 'Em atraso',            'class' => 'cancelado'],
        'negado'               => ['status' => 'negado',               'label' => 'Negado',               'class' => 'cancelado'],
        'cancelado'            => ['status' => 'cancelado',            'label' => 'Cancelado',            'class' => 'cancelado'],
        'finalizado'           => ['status' => 'finalizado',           'label' => 'Devolvido',             'class' => 'finalizado'],
        'devolvido'            => ['status' => 'finalizado',           'label' => 'Devolvido',             'class' => 'finalizado'],
    ];

    if (isset($mapa[$raw])) {
        return $mapa[$raw];
    }

    $norm = $raw !== '' ? $raw : 'enviado';
    return [
        'status' => $norm,
        'label'  => ucfirst(str_replace('-', ' ', $norm)),
        'class'  => 'enviado',
    ];
}

/**
 * Indica se um pedido ativo do estudante já passou do prazo previsto de devolução.
 */
function pedidoEstaEmAtraso(string $status, ?string $dataDevolucaoPrevista, ?string $hojeIso = null): bool
{
    $raw = strtolower(trim($status));
    if ($raw === 'em-atraso') {
        return true;
    }
    if (!in_array($raw, ['em-andamento', 'renovacao-solicitada'], true)) {
        return false;
    }
    $devPrev = substr(trim((string) ($dataDevolucaoPrevista ?? '')), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $devPrev)) {
        return false;
    }
    $hoje = $hojeIso ?? (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    return $hoje > $devPrev;
}

/**
 * Busca os itens de vários pedidos em uma única consulta para exibição de título nos cards.
 * @param list<int> $idsPedidos
 * @return array<int, array{titulo:string,extras:string,resumo_completo:string,itens:list<array{nome:string,quantidade:int}>}>
 */
function pedidoResumoItensLote(PDO $pdo, array $idsPedidos): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $idsPedidos), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }

    $tabela = null;
    $colunas = [];
    foreach (['Item_Pedido', 'BemPedido'] as $candidata) {
        $stmtCols = $pdo->prepare('
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tabela
        ');
        $stmtCols->execute(['tabela' => $candidata]);
        $cols = $stmtCols->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($cols)) {
            $tabela = $candidata;
            $colunas = $cols;
            break;
        }
    }

    if ($tabela === null || !in_array('id_pedido', $colunas, true)) {
        return [];
    }

    $compCol = in_array('id_comp', $colunas, true) ? 'id_comp'
        : (in_array('id_componente', $colunas, true) ? 'id_componente' : null);
    $qtdCol = in_array('qtd_solicitada', $colunas, true) ? 'qtd_solicitada'
        : (in_array('quantidade', $colunas, true) ? 'quantidade' : null);
    $ordCol = in_array('id_item', $colunas, true) ? 'i.id_item ASC' : 'c.nome ASC';

    if ($compCol === null || $qtdCol === null) {
        return [];
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("
        SELECT i.id_pedido, c.nome, i.{$qtdCol} AS quantidade
        FROM {$tabela} i
        JOIN Componente c ON c.id_comp = i.{$compCol}
        WHERE i.id_pedido IN ({$ph})
        ORDER BY i.id_pedido ASC, {$ordCol}
    ");
    $stmt->execute($ids);

    $agrupado = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pid = (int) $row['id_pedido'];
        $agrupado[$pid][] = [
            'nome' => trim((string) ($row['nome'] ?? '')),
            'quantidade' => (int) ($row['quantidade'] ?? 1),
        ];
    }

    $resultado = [];
    foreach ($agrupado as $pid => $itens) {
        $itensValidos = array_values(array_filter($itens, static fn(array $it): bool => $it['nome'] !== ''));
        if ($itensValidos === []) {
            continue;
        }
        $primeiro = $itensValidos[0]['nome'];
        $restantes = count($itensValidos) - 1;
        $extras = $restantes > 0
            ? ('+' . $restantes . ($restantes === 1 ? ' item' : ' itens'))
            : '';
        $nomesCompletos = array_map(
            static fn(array $it): string => $it['quantidade'] > 1
                ? ($it['nome'] . ' (×' . $it['quantidade'] . ')')
                : $it['nome'],
            $itensValidos
        );
        $resultado[$pid] = [
            'titulo' => $primeiro,
            'extras' => $extras,
            'resumo_completo' => implode(', ', $nomesCompletos),
            'itens' => $itensValidos,
        ];
    }

    return $resultado;
}

function garantirTabelaPedidoHistorico(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS Pedido_Historico (
        id_historico INT          NOT NULL AUTO_INCREMENT,
        id_pedido    INT          NOT NULL,
        status       VARCHAR(30)  NOT NULL,
        descricao    TEXT         NOT NULL,
        id_ator      INT              NULL,
        nome_ator    VARCHAR(150)     NULL,
        papel_ator   VARCHAR(30)      NULL,
        criado_em    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id_historico),
        KEY idx_ph_pedido_data (id_pedido, criado_em, id_historico),
        CONSTRAINT fk_ph_pedido FOREIGN KEY (id_pedido) REFERENCES Pedido (id_pedido) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_ph_ator   FOREIGN KEY (id_ator)   REFERENCES Usuario (id_user)  ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function registrarHistoricoPedido(
    PDO $pdo,
    int $idPedido,
    string $status,
    string $descricao,
    ?int $idAtor = null,
    ?string $nomeAtor = null,
    ?string $papelAtor = null,
    ?string $criadoEm = null
): void {
    if ($idPedido <= 0) {
        return;
    }
    $descricao = trim($descricao);
    if ($descricao === '') {
        return;
    }
    $statusNorm = pedidoNormalizarStatus($status);
    $nomeLimpo = $nomeAtor !== null ? trim($nomeAtor) : null;
    if ($nomeLimpo === '') {
        $nomeLimpo = null;
    }
    $papelLimpo = $papelAtor !== null ? strtolower(trim($papelAtor)) : null;
    if ($papelLimpo === '') {
        $papelLimpo = null;
    }
    $agora = $criadoEm ?? (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');

    try {
        $stmt = $pdo->prepare('
            INSERT INTO Pedido_Historico (id_pedido, status, descricao, id_ator, nome_ator, papel_ator, criado_em)
            VALUES (:id_pedido, :status, :descricao, :id_ator, :nome_ator, :papel_ator, :criado_em)
        ');
        $stmt->execute([
            'id_pedido' => $idPedido,
            'status' => $statusNorm,
            'descricao' => $descricao,
            'id_ator' => ($idAtor !== null && $idAtor > 0) ? $idAtor : null,
            'nome_ator' => $nomeLimpo !== null ? mb_substr($nomeLimpo, 0, 150, 'UTF-8') : null,
            'papel_ator' => $papelLimpo !== null ? mb_substr($papelLimpo, 0, 30, 'UTF-8') : null,
            'criado_em' => $agora,
        ]);
    } catch (Throwable) {
        /* Não interrompe o fluxo principal caso o histórico ainda não exista em ambiente legado. */
    }
}

function pedidoFormatarDataHistorico(?string $valor): string
{
    $valor = trim((string) $valor);
    if ($valor === '') {
        return '—';
    }
    $ts = strtotime($valor);
    if ($ts === false) {
        return $valor;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
        return date('d/m/Y', $ts);
    }
    $hora = date('H:i:s', $ts);
    return $hora === '00:00:00' ? date('d/m/Y', $ts) : date('d/m/Y \à\s H:i', $ts);
}

function pedidoRotuloPapel(?string $papel): string
{
    return match (strtolower(trim((string) $papel))) {
        'laboratorista' => 'Laboratorista',
        'admin' => 'Administrador',
        'estudante' => 'Solicitante',
        default => 'Responsável',
    };
}

/**
 * Carrega a linha do tempo real de Pedido_Historico, com reconstrução automática
 * para pedidos legados criados antes da tabela existir.
 *
 * @return list<array{data:string,status:string,status_class:string,status_label:string,descricao:string,ator_nome:string,ator_papel:string,ator_rotulo:string}>
 */
function listarHistoricoPedido(PDO $pdo, array $pedidoRow, ?string $nomeSolicitante = null, string $perfil = 'estudante'): array
{
    $idPedido = (int) ($pedidoRow['id_pedido'] ?? 0);
    if ($idPedido <= 0) {
        return [];
    }

    $entradas = [];
    try {
        $stmt = $pdo->prepare('
            SELECT h.status, h.descricao, h.nome_ator, h.papel_ator, h.criado_em, u.nome AS usuario_nome, u.tipo_perfil AS usuario_perfil
            FROM Pedido_Historico h
            LEFT JOIN Usuario u ON u.id_user = h.id_ator
            WHERE h.id_pedido = :id_pedido
            ORDER BY h.criado_em ASC, h.id_historico ASC
        ');
        $stmt->execute(['id_pedido' => $idPedido]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $info = pedidoStatusInfo((string) ($row['status'] ?? 'enviado'), $perfil);
            $atorNome = trim((string) ($row['nome_ator'] ?? ''));
            if ($atorNome === '') {
                $atorNome = trim((string) ($row['usuario_nome'] ?? ''));
            }
            $atorPapel = trim((string) ($row['papel_ator'] ?? ''));
            if ($atorPapel === '') {
                $atorPapel = trim((string) ($row['usuario_perfil'] ?? ''));
            }
            $entradas[] = [
                'data' => pedidoFormatarDataHistorico((string) ($row['criado_em'] ?? '')),
                'status' => $info['status'],
                'status_class' => $info['class'],
                'status_label' => $info['label'],
                'descricao' => trim((string) ($row['descricao'] ?? '')),
                'ator_nome' => $atorNome,
                'ator_papel' => $atorPapel,
                'ator_rotulo' => pedidoRotuloPapel($atorPapel),
            ];
        }
    } catch (Throwable) {
        /* Fallback abaixo se a tabela ainda não existir */
    }

    if ($entradas !== []) {
        return $entradas;
    }

    /* Fallback para pedidos legados (anteriores à tabela Pedido_Historico) */
    $respNome = trim((string) ($pedidoRow['nome_laboratorista_responsavel'] ?? ''));
    if ($respNome === '' && !empty($pedidoRow['id_laboratorista_responsavel'])) {
        try {
            $stResp = $pdo->prepare('SELECT nome FROM Usuario WHERE id_user = :id LIMIT 1');
            $stResp->execute(['id' => (int) $pedidoRow['id_laboratorista_responsavel']]);
            $respNome = trim((string) ($stResp->fetchColumn() ?: ''));
        } catch (Throwable) {}
    }

    $solicitante = trim((string) ($nomeSolicitante ?? ''));
    $infoEnv = pedidoStatusInfo('enviado');
    $descEnv = 'Pedido enviado para análise do laboratório.';
    if (!empty($pedidoRow['retirada_prevista']) && !empty($pedidoRow['devolucao_prevista'])) {
        $descEnv .= ' Período solicitado: retirada em ' . $pedidoRow['retirada_prevista']
            . ' e devolução até ' . $pedidoRow['devolucao_prevista'] . '.';
    }
    $entradas[] = [
        'data' => pedidoFormatarDataHistorico((string) ($pedidoRow['data_criacao_raw'] ?? $pedidoRow['data_criacao_fmt'] ?? '')),
        'status' => $infoEnv['status'],
        'status_class' => $infoEnv['class'],
        'status_label' => $infoEnv['label'],
        'descricao' => $descEnv,
        'ator_nome' => $solicitante,
        'ator_papel' => 'estudante',
        'ator_rotulo' => 'Solicitante',
    ];

    $statusVistos = ['enviado' => true];
    $labDetectado = $respNome;

    try {
        $stmtNotCols = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Notificacao'");
        $stmtNotCols->execute();
        $notCols = $stmtNotCols->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('id_pedido', $notCols, true)) {
            $dataCol = in_array('data', $notCols, true) ? 'data' : (in_array('data_criacao', $notCols, true) ? 'data_criacao' : null);
            $selectDataNot = $dataCol !== null ? $dataCol : 'NULL';
            $orderNot = $dataCol !== null ? "{$dataCol} ASC, id_not ASC" : 'id_not ASC';
            $stmtNot = $pdo->prepare("SELECT mensagem, {$selectDataNot} AS criado_em FROM Notificacao WHERE id_pedido = :id ORDER BY {$orderNot}");
            $stmtNot->execute(['id' => $idPedido]);
            foreach ($stmtNot->fetchAll(PDO::FETCH_ASSOC) as $n) {
                $msg = trim((string) ($n['mensagem'] ?? ''));
                if ($msg === '') {
                    continue;
                }
                $mLower = mb_strtolower($msg, 'UTF-8');
                $atorEvento = $labDetectado;
                $stEvento = 'enviado';
                $descEvento = $msg;

                if (preg_match('/^(.+?)\s+assumiu o atendimento do seu pedido\.?/iu', $msg, $mAssumiu)) {
                    $labDetectado = trim($mAssumiu[1]);
                    $atorEvento = $labDetectado;
                    $descEvento = 'Assumiu o atendimento do pedido para análise.';
                    $stEvento = 'enviado';
                } elseif (str_contains($mLower, 'pedido aprovado')) {
                    $stEvento = 'em-separacao';
                } elseif (str_contains($mLower, 'está pronto') || str_contains($mLower, 'pronto para retirada')) {
                    $stEvento = 'pronto-para-retirada';
                } elseif (str_contains($mLower, 'extensão foi aprovada') || str_contains($mLower, 'extensão foi negada')) {
                    $stEvento = 'em-andamento';
                } elseif (str_contains($mLower, 'pedido negado')) {
                    $stEvento = 'negado';
                } elseif (str_contains($mLower, 'pedido cancelado')) {
                    $stEvento = 'cancelado';
                } elseif (str_contains($mLower, 'devolução registrada') || str_contains($mLower, 'finalizado')) {
                    $stEvento = 'finalizado';
                } else {
                    continue;
                }

                $infoEv = pedidoStatusInfo($stEvento, $perfil);
                $statusVistos[$infoEv['status']] = true;
                $entradas[] = [
                    'data' => pedidoFormatarDataHistorico((string) ($n['criado_em'] ?? '')),
                    'status' => $infoEv['status'],
                    'status_class' => $infoEv['class'],
                    'status_label' => $infoEv['label'],
                    'descricao' => $descEvento,
                    'ator_nome' => $atorEvento,
                    'ator_papel' => 'laboratorista',
                    'ator_rotulo' => 'Laboratorista',
                ];
            }
        }
    } catch (Throwable) {}

    $statusAtual = pedidoNormalizarStatus((string) ($pedidoRow['status_pedido'] ?? 'enviado'));
    if (!empty($pedidoRow['retirada_registrada_em']) || !empty($pedidoRow['data_retirada_real'])) {
        if (!isset($statusVistos['em-andamento'])) {
            $infoAnd = pedidoStatusInfo('em-andamento', $perfil);
            $statusVistos['em-andamento'] = true;
            $entradas[] = [
                'data' => pedidoFormatarDataHistorico((string) ($pedidoRow['retirada_registrada_em'] ?? $pedidoRow['data_retirada_real'] ?? '')),
                'status' => $infoAnd['status'],
                'status_class' => $infoAnd['class'],
                'status_label' => $infoAnd['label'],
                'descricao' => 'Retirada do material confirmada. Empréstimo em andamento.',
                'ator_nome' => $labDetectado,
                'ator_papel' => 'laboratorista',
                'ator_rotulo' => 'Laboratorista',
            ];
        }
    }

    if (!isset($statusVistos[$statusAtual])) {
        $infoAtual = pedidoStatusInfo($statusAtual, $perfil);
        $descFallback = match ($statusAtual) {
            'em-separacao' => 'Pedido aprovado e em separação pelo laboratório.',
            'pronto-para-retirada' => 'Material separado e pronto para retirada no laboratório.',
            'em-andamento' => 'Retirada confirmada. Empréstimo em andamento.',
            'renovacao-solicitada' => 'Solicitação de renovação enviada pelo estudante.',
            'em-atraso' => 'Prazo de devolução excedido. Pedido em atraso.',
            'finalizado' => 'Devolução registrada e pedido finalizado.',
            'negado' => 'Pedido negado pelo laboratório.',
            'cancelado' => 'Pedido cancelado.',
            default => 'Status atualizado para ' . $infoAtual['label'] . '.',
        };
        $ehEstudanteEvento = $statusAtual === 'renovacao-solicitada';
        $entradas[] = [
            'data' => pedidoFormatarDataHistorico((string) ($pedidoRow['devolucao_registrada_em'] ?? $pedidoRow['data_atualizacao_raw'] ?? $pedidoRow['data_atualizacao_fmt'] ?? $pedidoRow['data_criacao_raw'] ?? '')),
            'status' => $infoAtual['status'],
            'status_class' => $infoAtual['class'],
            'status_label' => $infoAtual['label'],
            'descricao' => $descFallback,
            'ator_nome' => $ehEstudanteEvento ? $solicitante : $labDetectado,
            'ator_papel' => $ehEstudanteEvento ? 'estudante' : 'laboratorista',
            'ator_rotulo' => $ehEstudanteEvento ? 'Solicitante' : 'Laboratorista',
        ];
    }

    return $entradas;
}
