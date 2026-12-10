<?php
declare(strict_types=1);

const NOTIFICACAO_NOVO_PEDIDO_LAB = 'novo_pedido_lab';

/** Grava uma cópia por laboratorista ativo, dentro da transação do pedido. */
function notificarLaboratoristasNovoPedido(PDO $pdo, int $idPedido, string $titulo, string $mensagem): int
{
    $stmtLabs = $pdo->prepare("
        SELECT lab.id_user
        FROM Usuario lab
        WHERE lab.tipo_perfil = 'laboratorista' AND COALESCE(lab.bloqueado, 0) = 0
          AND NOT EXISTS (
              SELECT 1 FROM Notificacao n
              WHERE n.id_user = lab.id_user AND n.id_pedido = ? AND n.tipo = ?
          )
        ORDER BY lab.id_user
    ");
    $stmtLabs->execute([$idPedido, NOTIFICACAO_NOVO_PEDIDO_LAB]);
    $destinatarios = $stmtLabs->fetchAll(PDO::FETCH_COLUMN);
    $inserir = $pdo->prepare('INSERT INTO Notificacao (id_user, titulo, mensagem, tipo, id_pedido, lida) VALUES (?, ?, ?, ?, ?, 0)');
    foreach ($destinatarios as $idLab) {
        $inserir->execute([$idLab, $titulo, $mensagem, NOTIFICACAO_NOVO_PEDIDO_LAB, $idPedido]);
    }
    return count($destinatarios);
}

function resumoNotificacoesNaoLidas(PDO $pdo, int $idUsuario, string $perfil): array
{
    $sql = "SELECT
        SUM(CASE WHEN tipo IN ('aviso', 'aviso_adm') THEN 1 ELSE 0 END) AS avisos,
        SUM(CASE WHEN tipo IN ('aviso', 'aviso_adm') THEN 0 ELSE 1 END) AS pedidos
        FROM Notificacao WHERE id_user = :id AND COALESCE(lida, 0) = 0";
    $tipoNovo = NOTIFICACAO_NOVO_PEDIDO_LAB;
    if ($perfil === 'laboratorista') $sql .= " AND tipo IN ('aviso', 'aviso_adm', '{$tipoNovo}')";
    if ($perfil === 'estudante') $sql .= " AND (tipo IS NULL OR tipo <> '{$tipoNovo}')";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['id' => $idUsuario]);
    $contagem = $stmt->fetch(PDO::FETCH_ASSOC);
    $avisos = (int) ($contagem['avisos'] ?? 0);
    $pedidos = (int) ($contagem['pedidos'] ?? 0);
    return ['total' => $avisos + $pedidos, 'avisos' => $avisos, 'pedidos' => $pedidos];
}

/** @return list<int> */
function notificacoesIdsValidos(mixed $bruto): array
{
    $lista = is_array($bruto) ? $bruto : preg_split('/\s*,\s*/', trim((string) $bruto), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($lista)) {
        return [];
    }
    $ids = [];
    foreach ($lista as $valor) {
        $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $ids[$id] = (int) $id;
            if (count($ids) >= 500) {
                break;
            }
        }
    }
    return array_values($ids);
}

/** @param list<int> $ids */
function marcarNotificacoesLidas(PDO $pdo, int $idUsuario, string $grupo, array $ids = []): int
{
    $filtroTipo = match ($grupo) {
        'avisos' => "AND tipo IN ('aviso', 'aviso_adm')",
        'pedidos' => "AND tipo NOT IN ('aviso', 'aviso_adm', '" . NOTIFICACAO_NOVO_PEDIDO_LAB . "')",
        'novos_pedidos' => "AND tipo = '" . NOTIFICACAO_NOVO_PEDIDO_LAB . "'",
        'todas' => '',
        default => throw new InvalidArgumentException('Grupo de notificações inválido.'),
    };

    $params = [$idUsuario];
    $filtroIds = '';
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $filtroIds = " AND id_not IN ({$placeholders})";
        array_push($params, ...$ids);
    }

    $stmt = $pdo->prepare("
        UPDATE Notificacao
        SET lida = 1
        WHERE id_user = ? AND COALESCE(lida, 0) = 0 {$filtroTipo}{$filtroIds}
    ");
    $stmt->execute($params);
    return $stmt->rowCount();
}

/** Separa também avisos antigos, que gravavam remetente e texto na mesma linha. */
function separarRemetenteNotificacao(string $mensagem): array
{
    if (preg_match('/\A\s*((?:Admin(?:istrador)?|Laboratorista)\s+[^\r\n]+?\s+te enviou:)\s*(.*)\z/isu', $mensagem, $partes)) {
        return ['remetente' => $partes[1], 'mensagem' => $partes[2]];
    }
    return ['remetente' => '', 'mensagem' => $mensagem];
}
