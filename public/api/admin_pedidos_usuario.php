<?php
require_once '../includes/auth_check.php';
checkAccess(['admin']);

require_once '../../src/config/database.php';
require_once '../../src/services/pedidos_limites.php';

header('Content-Type: application/json');

$id_user = (int) ($_GET['id_user'] ?? 0);

if (!$id_user) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'erro' => 'ID inválido']);
    exit;
}

try {
    $pdo = db();

    $getCols = static function (PDO $pdo, string $table): array {
        $stmt = $pdo->prepare('
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
        ');
        $stmt->execute(['table' => $table]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };

    $stmtUser = $pdo->prepare('SELECT id_user, nome, tipo_perfil FROM Usuario WHERE id_user = ?');
    $stmtUser->execute([$id_user]);
    $usuario = $stmtUser->fetch(PDO::FETCH_ASSOC);

    if (!$usuario) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Usuário não encontrado']);
        exit;
    }

    $pedidoCols = $getCols($pdo, 'Pedido');
    $usuarioCols = $getCols($pdo, 'Usuario');
    $itemCols = $getCols($pdo, 'Item_Pedido');

    $selectNumero = in_array('numero_pedido', $pedidoCols, true) ? 'p.numero_pedido' : 'p.id_pedido';
    $selectRetPrev = in_array('data_retirada_prevista', $pedidoCols, true) ? 'p.data_retirada_prevista' : 'NULL';
    $selectRetReal = in_array('data_retirada_real', $pedidoCols, true) ? 'p.data_retirada_real' : 'NULL';
    $selectObs = in_array('obs_laboratorista', $pedidoCols, true) ? 'p.obs_laboratorista' : 'NULL';
    $selectFluxo = in_array('fluxo_livre_laboratoristas', $pedidoCols, true) ? 'p.fluxo_livre_laboratoristas' : '0';
    $selectLabId = in_array('id_laboratorista_responsavel', $pedidoCols, true) ? 'p.id_laboratorista_responsavel' : 'NULL';
    $selectLabNome = in_array('nome_laboratorista_responsavel', $pedidoCols, true) ? 'p.nome_laboratorista_responsavel' : 'NULL';
    $selectFoto = in_array('foto_perfil', $usuarioCols, true) ? 'aluno.foto_perfil' : 'NULL';
    $selectMat = in_array('matricula', $usuarioCols, true) ? 'aluno.matricula' : 'NULL';
    $selectTurma = in_array('turma', $usuarioCols, true) ? 'aluno.turma' : 'NULL';

    $ehLaboratorista = $usuario['tipo_perfil'] === 'laboratorista';
    $filtroUsuario = 'p.id_user = ?';
    $joinAtendente = $joinEncerramento = '';
    $encerradoPeloLab = '0';
    $atendidoPeloLab = '0';
    $disponivelParaTodos = '(p.status ' . PEDIDOS_STATUS_ABERTOS_SQL
        . " AND ({$selectFluxo} = 1 OR COALESCE({$selectLabId}, 0) = 0)"
        . (in_array('arquivado_lab', $pedidoCols, true) ? ' AND COALESCE(p.arquivado_lab, 0) = 0' : '') . ')';
    $temHistorico = $getCols($pdo, 'Pedido_Historico') !== [];
    $resumoRelatorios = null;
    if ($ehLaboratorista) {
        $joinAtendente = 'JOIN Usuario atendente ON atendente.id_user = ?';
        $atendidoPeloLab = "COALESCE({$selectLabId} = atendente.id_user, 0)";
        $encerramentoLegado = "p.status IN ('finalizado', 'devolvido') AND {$atendidoPeloLab}";
        $encerradoPeloLab = "({$encerramentoLegado})";
        if ($temHistorico) {
            $joinEncerramento = "LEFT JOIN Pedido_Historico encerramento ON encerramento.id_historico = (
                SELECT h.id_historico FROM Pedido_Historico h
                WHERE h.id_pedido = p.id_pedido
                  AND h.status IN ('finalizado', 'devolvido', 'negado', 'cancelado')
                  AND (h.status = p.status OR (h.status IN ('finalizado', 'devolvido') AND p.status IN ('finalizado', 'devolvido')))
                ORDER BY h.criado_em DESC, h.id_historico DESC LIMIT 1
            )";
            $encerradoPeloLab = "CASE WHEN encerramento.id_historico IS NULL THEN ({$encerramentoLegado})
                ELSE COALESCE(encerramento.id_ator = atendente.id_user AND encerramento.papel_ator = 'laboratorista', 0) END";
            $atendidoPeloLab = "({$atendidoPeloLab} OR EXISTS (
                SELECT 1 FROM Pedido_Historico h
                WHERE h.id_pedido = p.id_pedido AND h.id_ator = atendente.id_user AND h.papel_ator = 'laboratorista'
            ))";
        }
        $filtroUsuario = "p.id_user <> atendente.id_user AND ({$atendidoPeloLab} OR {$disponivelParaTodos})";

        if ($getCols($pdo, 'Relatorio') !== []) {
            $stmtResumo = $pdo->prepare('SELECT COUNT(*) AS gerados, COUNT(enviado_em) AS enviados FROM Relatorio WHERE id_autor = ?');
            $stmtResumo->execute([$id_user]);
            $resumoRelatorios = array_map('intval', $stmtResumo->fetch(PDO::FETCH_ASSOC));
        }
    }
    $stmt = $pdo->prepare("
        SELECT p.id_pedido,
               {$selectNumero} AS numero_pedido,
               p.status,
               p.data_criacao,
               {$selectRetPrev} AS data_retirada_prevista,
               {$selectRetReal} AS data_retirada_real,
               p.data_devolucao_prevista,
               p.data_devolucao_real,
               {$selectObs} AS obs_laboratorista,
               {$selectFluxo} AS fluxo_livre_laboratoristas,
               {$selectLabId} AS id_laboratorista_responsavel,
               COALESCE(NULLIF(lab.nome, ''), NULLIF({$selectLabNome}, '')) AS nome_laboratorista_responsavel,
               aluno.nome AS nome_aluno,
               {$selectFoto} AS foto_aluno,
               {$selectMat} AS matricula_aluno,
               {$selectTurma} AS turma_aluno,
               {$encerradoPeloLab} AS encerrado_pelo_laboratorista,
               {$atendidoPeloLab} AS atendido_pelo_laboratorista,
               {$disponivelParaTodos} AS disponivel_para_todos,
               (SELECT COUNT(*) FROM Item_Pedido ip WHERE ip.id_pedido = p.id_pedido) AS total_itens
        FROM Pedido p
        {$joinAtendente}
        LEFT JOIN Usuario aluno ON aluno.id_user = p.id_user
        LEFT JOIN Usuario lab ON lab.id_user = {$selectLabId}
        {$joinEncerramento}
        WHERE {$filtroUsuario}
        ORDER BY p.data_criacao DESC, p.id_pedido DESC
    ");
    $stmt->execute([$id_user]);
    $pedidos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $itensPorPedido = [];
    $relatoriosEnviadosPorPedido = [];
    $relatoriosRascunhoPorPedido = [];
    $avaliacaoPorPedido = [];
    $acoesLaboratorioPorPedido = [];

    if (!empty($pedidos)) {
        $ids = array_map(static fn (array $row): int => (int) $row['id_pedido'], $pedidos);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        if ($temHistorico) {
            $stmtAcoes = $pdo->prepare("
                SELECT h.id_pedido, h.id_ator, COALESCE(NULLIF(h.nome_ator, ''), u.nome) AS autor,
                       h.descricao, h.criado_em
                FROM Pedido_Historico h
                LEFT JOIN Usuario u ON u.id_user = h.id_ator
                WHERE h.id_pedido IN ({$placeholders}) AND h.papel_ator = 'laboratorista'
                ORDER BY h.criado_em DESC, h.id_historico DESC
            ");
            $stmtAcoes->execute($ids);
            foreach ($stmtAcoes->fetchAll(PDO::FETCH_ASSOC) as $acao) {
                $acoesLaboratorioPorPedido[(int) $acao['id_pedido']][] = [
                    'id_ator' => $acao['id_ator'] !== null ? (int) $acao['id_ator'] : null,
                    'autor' => $acao['autor'],
                    'descricao' => $acao['descricao'],
                    'criado_em' => $acao['criado_em'],
                ];
            }
        }

        try {
            $qtdAprovSql = in_array('qtd_aprovada', $itemCols, true) ? 'ip.qtd_aprovada' : 'NULL';
            $estadoDevSql = in_array('estado_devolucao', $itemCols, true) ? 'ip.estado_devolucao' : 'NULL';
            $stmtItens = $pdo->prepare("
                SELECT ip.id_pedido, ip.qtd_solicitada, {$qtdAprovSql} AS qtd_aprovada,
                       {$estadoDevSql} AS estado_devolucao,
                       c.id_comp, c.nome AS nome_comp, c.imagem_url
                FROM Item_Pedido ip
                JOIN Componente c ON c.id_comp = ip.id_comp
                WHERE ip.id_pedido IN ({$placeholders})
                ORDER BY c.nome ASC
            ");
            $stmtItens->execute($ids);
            foreach ($stmtItens->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $pid = (int) $item['id_pedido'];
                $itensPorPedido[$pid][] = [
                    'id_comp' => (int) $item['id_comp'],
                    'nome_comp' => (string) $item['nome_comp'],
                    'imagem_url' => $item['imagem_url'] !== null ? resolverUrlImagem((string) $item['imagem_url']) : '',
                    'qtd_solicitada' => (int) $item['qtd_solicitada'],
                    'qtd_aprovada' => $item['qtd_aprovada'] !== null ? (int) $item['qtd_aprovada'] : null,
                    'estado_devolucao' => $item['estado_devolucao'] !== null ? (string) $item['estado_devolucao'] : '',
                ];
            }
        } catch (Throwable) {
            // Mantém resposta funcional caso Item_Pedido/Componente falhe.
        }

        try {
            $stmtHistFin = $pdo->prepare("
                SELECT h.id_pedido, h.descricao, h.nome_ator, h.criado_em
                FROM Pedido_Historico h
                INNER JOIN (
                    SELECT id_pedido, MAX(id_historico) AS max_id
                    FROM Pedido_Historico
                    WHERE status = 'finalizado' AND id_pedido IN ({$placeholders})
                    GROUP BY id_pedido
                ) m ON m.max_id = h.id_historico
            ");
            $stmtHistFin->execute($ids);
            foreach ($stmtHistFin->fetchAll(PDO::FETCH_ASSOC) as $hf) {
                $avaliacaoPorPedido[(int) $hf['id_pedido']] = [
                    'descricao' => (string) ($hf['descricao'] ?? ''),
                    'nome_ator' => (string) ($hf['nome_ator'] ?? ''),
                    'criado_em' => (string) ($hf['criado_em'] ?? ''),
                ];
            }
        } catch (Throwable) {
            // Tabela Pedido_Historico opcional em bancos legados.
        }

        try {
            $stmtRel = $pdo->prepare("
                SELECT rp.id_pedido, r.id_relatorio, r.tipo, r.nome_autor, r.criado_em, r.enviado_em, r.lido
                FROM Relatorio_Pedido rp
                JOIN Relatorio r ON r.id_relatorio = rp.id_relatorio
                WHERE rp.id_pedido IN ({$placeholders})
                ORDER BY COALESCE(r.enviado_em, r.criado_em) DESC, r.id_relatorio DESC
            ");
            $stmtRel->execute($ids);
            foreach ($stmtRel->fetchAll(PDO::FETCH_ASSOC) as $rel) {
                $pid = (int) $rel['id_pedido'];
                if ($rel['enviado_em'] !== null) {
                    $relatoriosEnviadosPorPedido[$pid][] = [
                        'id_relatorio' => (int) $rel['id_relatorio'],
                        'tipo' => (string) $rel['tipo'],
                        'nome_autor' => (string) $rel['nome_autor'],
                        'criado_em' => (string) $rel['criado_em'],
                        'enviado_em' => (string) $rel['enviado_em'],
                        'lido' => (int) ($rel['lido'] ?? 0) === 1,
                    ];
                } else {
                    $relatoriosRascunhoPorPedido[$pid] = true;
                }
            }
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '42S02') {
                throw $erro;
            }
            // Bancos anteriores ao módulo ainda podem consultar os pedidos.
        }
    }

    $hojeIso = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');

    foreach ($pedidos as &$ped) {
        $pid = (int) $ped['id_pedido'];
        $enviados = $relatoriosEnviadosPorPedido[$pid] ?? [];
        $ped['tem_relatorio'] = !empty($enviados);
        $ped['tem_relatorio_rascunho'] = empty($enviados) && isset($relatoriosRascunhoPorPedido[$pid]);
        $ped['relatorios_enviados'] = $enviados;
        $ped['itens'] = $itensPorPedido[$pid] ?? [];
        $ped['avaliacao_devolucao'] = $avaliacaoPorPedido[$pid] ?? null;
        $ped['foto_aluno'] = !empty($ped['foto_aluno']) ? resolverUrlImagem((string) $ped['foto_aluno']) : null;
        $ped['fluxo_livre_laboratoristas'] = (int) ($ped['fluxo_livre_laboratoristas'] ?? 0);
        $ped['id_laboratorista_responsavel'] = !empty($ped['id_laboratorista_responsavel']) ? (int) $ped['id_laboratorista_responsavel'] : null;
        $ped['encerrado_pelo_laboratorista'] = (bool) $ped['encerrado_pelo_laboratorista'];
        $ped['atendido_pelo_laboratorista'] = (bool) $ped['atendido_pelo_laboratorista'];
        $ped['disponivel_para_todos'] = (bool) $ped['disponivel_para_todos'];
        $ped['acoes_laboratorio'] = $acoesLaboratorioPorPedido[$pid] ?? [];
    }
    unset($ped);

    echo json_encode([
        'ok' => true,
        'hoje' => $hojeIso,
        'usuario' => $usuario,
        'pedidos' => $pedidos,
        'resumo_relatorios' => $resumoRelatorios,
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Erro interno']);
}
