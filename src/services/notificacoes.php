<?php
declare(strict_types=1);

function resumoNotificacoesNaoLidas(PDO $pdo, int $idUsuario, string $perfil): array
{
    $sql = "SELECT
        SUM(CASE WHEN tipo IN ('aviso', 'aviso_adm') THEN 1 ELSE 0 END) AS avisos,
        SUM(CASE WHEN tipo IN ('aviso', 'aviso_adm') THEN 0 ELSE 1 END) AS pedidos
        FROM Notificacao WHERE id_user = :id AND COALESCE(lida, 0) = 0";
    if ($perfil === 'laboratorista') $sql .= " AND tipo IN ('aviso', 'aviso_adm')";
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
        'pedidos' => "AND tipo NOT IN ('aviso', 'aviso_adm')",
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
