<?php
declare(strict_types=1);

const HISTORICO_CORTE_SQL = 'CURRENT_TIMESTAMP - INTERVAL 30 DAY';
const NOTIFICACAO_VISIVEL_SQL = '(lida = 0 OR resposta_pendente = 1 OR data >= ' . HISTORICO_CORTE_SQL . ')';

/** Limita a limpeza a uma execução por dia por banco. A marcação e as exclusões são atômicas. */
function limparHistoricosVencidos(PDO $pdo): void
{
    $limpezaPendente = "id_configuracao = 1 AND ultima_limpeza <= CURRENT_TIMESTAMP - INTERVAL 1 DAY";
    if (!$pdo->query("SELECT 1 FROM Retencao_Historicos WHERE {$limpezaPendente}")->fetchColumn()) {
        return;
    }

    $pdo->beginTransaction();
    try {
        if ($pdo->exec("UPDATE Retencao_Historicos SET ultima_limpeza = CURRENT_TIMESTAMP WHERE {$limpezaPendente}")) {
            $pdo->exec('DELETE FROM Log_Auditoria WHERE data_hora < ' . HISTORICO_CORTE_SQL);
            $pdo->exec('DELETE FROM Notificacao WHERE lida = 1 AND resposta_pendente = 0 AND data < ' . HISTORICO_CORTE_SQL);
        }
        $pdo->commit();
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}
