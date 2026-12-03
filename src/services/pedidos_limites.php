<?php
declare(strict_types=1);

const PEDIDOS_ATIVOS_PADRAO = 5;
const PEDIDOS_STATUS_ABERTOS_SQL = "NOT IN ('negado', 'cancelado', 'finalizado', 'devolvido')";

function pedidoLimiteAtivos(PDO $pdo): int
{
    $valor = $pdo->query('SELECT limite_ativos FROM Configuracao_Pedidos WHERE id_configuracao = 1')->fetchColumn();
    return $valor === false ? PEDIDOS_ATIVOS_PADRAO : (int) $valor;
}

function pedidoContarAtivos(PDO $pdo, int $usuario, string $colunaStatus): int
{
    if (!in_array($colunaStatus, ['status', 'status_pedido'], true)) {
        throw new InvalidArgumentException('Coluna de situação do pedido inválida.');
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Pedido WHERE id_user = ? AND {$colunaStatus} " . PEDIDOS_STATUS_ABERTOS_SQL);
    $stmt->execute([$usuario]);
    return (int) $stmt->fetchColumn();
}
