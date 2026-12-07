<?php
declare(strict_types=1);

require_once __DIR__ . '/relatorios_dados.php';

const RELATORIOS_POR_PAGINA = 20;

function relatorioAuditar(PDO $pdo, int $usuario, string $acao, array $detalhes): void
{
    $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
    $stmt = $pdo->prepare(
        "INSERT INTO Log_Auditoria (id_user, origem_ip, acao, tabela_afetada, detalhes_json)
         VALUES (?, ?, ?, 'Relatorio', ?)"
    );
    $stmt->execute([$usuario, $ip, $acao, json_encode($detalhes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
}

function relatorioGeradoPelaChave(PDO $pdo, int $autor, string $chave): ?int
{
    $stmt = $pdo->prepare('SELECT id_relatorio FROM Relatorio WHERE id_autor = ? AND chave_geracao = ?');
    $stmt->execute([$autor, $chave]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

function relatorioGerar(PDO $pdo, int $autor, string $nome, string $tipo, string $chave, array $filtros, array $rotulos): int
{
    $existente = relatorioGeradoPelaChave($pdo, $autor, $chave);
    if ($existente !== null) {
        return $existente;
    }

    $agora = relatorioAgora();
    $pdo->beginTransaction();
    try {
        [$conteudo, $pedidos, $total] = relatorioPreparar($pdo, $tipo, $filtros, $rotulos, $agora);
        $stmt = $pdo->prepare(
            'INSERT INTO Relatorio (id_autor, nome_autor, tipo, chave_geracao, filtros_json, conteudo_json, total_registros, criado_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $autor, $nome, $tipo, $chave,
            json_encode($filtros, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            json_encode($conteudo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $total, $agora->format('Y-m-d H:i:s'),
        ]);
        $id = (int) $pdo->lastInsertId();
        foreach (array_chunk($pedidos, 250) as $lote) {
            $params = implode(',', array_fill(0, count($lote), '?'));
            $vinculo = $pdo->prepare(
                "INSERT INTO Relatorio_Pedido (id_relatorio, id_pedido)
                 SELECT ?, id_pedido FROM Pedido WHERE id_pedido IN ($params)"
            );
            $vinculo->execute([$id, ...$lote]);
        }
        relatorioAuditar($pdo, $autor, 'relatorio_gerado', ['id' => $id, 'tipo' => $tipo, 'filtros' => $filtros]);
        $pdo->commit();
        return $id;
    } catch (Throwable $erro) {
        $pdo->rollBack();
        if ($erro instanceof PDOException && $erro->getCode() === '23000') {
            $existente = relatorioGeradoPelaChave($pdo, $autor, $chave);
            if ($existente !== null) {
                return $existente;
            }
        }
        throw $erro;
    }
}

function relatorioConsultar(PDO $pdo, int $id, int $usuario, bool $admin): ?array
{
    if ($admin) {
        $stmt = $pdo->prepare(
            "SELECT r.id_relatorio, r.id_autor, r.nome_autor, r.tipo, r.filtros_json, r.conteudo_json,
                    r.total_registros, r.criado_em, r.enviado_em, r.lido, ra.arquivado_em
             FROM Relatorio r
             LEFT JOIN Relatorio_Arquivado ra ON ra.id_relatorio = r.id_relatorio AND ra.id_user = ?
             WHERE r.id_relatorio = ? AND (r.enviado_em IS NOT NULL OR r.tipo = 'gerencial')"
        );
        $stmt->execute([$usuario, $id]);
    } else {
        $stmt = $pdo->prepare(
            "SELECT r.id_relatorio, r.id_autor, r.nome_autor, r.tipo, r.filtros_json, r.conteudo_json,
                    r.total_registros, r.criado_em, r.enviado_em, r.lido, NULL AS arquivado_em
             FROM Relatorio r
             WHERE r.id_relatorio = ? AND r.id_autor = ?"
        );
        $stmt->execute([$id, $usuario]);
    }
    $registro = $stmt->fetch(PDO::FETCH_ASSOC);
    return $registro === false ? null : $registro;
}

function relatorioDefinirEnvio(PDO $pdo, int $id, int $usuario, bool $marcarLido): bool
{
    $pdo->beginTransaction();
    try {
        $acesso = $marcarLido ? 'enviado_em IS NOT NULL' : "id_autor = ? AND tipo IN ('estoque', 'emprestimos') AND total_registros > 0";
        $params = $marcarLido ? [$id] : [$id, $usuario];
        $stmt = $pdo->prepare("SELECT enviado_em, lido FROM Relatorio WHERE id_relatorio = ? AND $acesso FOR UPDATE");
        $stmt->execute($params);
        $registro = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$registro) {
            $pdo->rollBack();
            return false;
        }

        if ($marcarLido && !(int) $registro['lido']) {
            $pdo->prepare('UPDATE Relatorio SET lido = 1 WHERE id_relatorio = ?')->execute([$id]);
            relatorioAuditar($pdo, $usuario, 'relatorio_marcado_como_visto', ['id' => $id]);
        } elseif (!$marcarLido && $registro['enviado_em'] === null) {
            $pdo->prepare('UPDATE Relatorio SET enviado_em = ? WHERE id_relatorio = ?')
                ->execute([relatorioAgora()->format('Y-m-d H:i:s'), $id]);
            relatorioAuditar($pdo, $usuario, 'relatorio_enviado', ['id' => $id]);
        }
        $pdo->commit();
        return true;
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}

/**
 * Exclui apenas relatório próprio ainda não enviado.
 * @return 'ok'|'ja_enviado'|'nao_encontrado'
 */
function relatorioExcluirStatus(PDO $pdo, int $id, int $usuario): string
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT tipo, enviado_em FROM Relatorio
             WHERE id_relatorio = ? AND id_autor = ? AND tipo IN ('estoque', 'emprestimos')
             FOR UPDATE"
        );
        $stmt->execute([$id, $usuario]);
        $registro = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$registro) {
            $pdo->rollBack();
            return 'nao_encontrado';
        }
        if ($registro['enviado_em'] !== null) {
            $pdo->rollBack();
            return 'ja_enviado';
        }
        $pdo->prepare('DELETE FROM Relatorio_Pedido WHERE id_relatorio = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM Relatorio WHERE id_relatorio = ?')->execute([$id]);
        relatorioAuditar($pdo, $usuario, 'relatorio_excluido', ['id' => $id, 'tipo' => $registro['tipo']]);
        $pdo->commit();
        return 'ok';
    } catch (Throwable $erro) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $erro;
    }
}

function relatorioExcluir(PDO $pdo, int $id, int $usuario): bool
{
    return relatorioExcluirStatus($pdo, $id, $usuario) === 'ok';
}

function relatorioArquivar(PDO $pdo, int $id, int $adminId, bool $arquivar): bool
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id_relatorio FROM Relatorio WHERE id_relatorio = ? AND enviado_em IS NOT NULL FOR UPDATE');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) {
            $pdo->rollBack();
            return false;
        }
        if ($arquivar) {
            $ins = $pdo->prepare(
                'INSERT INTO Relatorio_Arquivado (id_relatorio, id_user, arquivado_em)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE arquivado_em = arquivado_em'
            );
            $ins->execute([$id, $adminId, relatorioAgora()->format('Y-m-d H:i:s')]);
            if ($ins->rowCount() > 0) {
                relatorioAuditar($pdo, $adminId, 'relatorio_arquivado', ['id' => $id]);
            }
        } else {
            $del = $pdo->prepare('DELETE FROM Relatorio_Arquivado WHERE id_relatorio = ? AND id_user = ?');
            $del->execute([$id, $adminId]);
            if ($del->rowCount() > 0) {
                relatorioAuditar($pdo, $adminId, 'relatorio_desarquivado', ['id' => $id]);
            }
        }
        $pdo->commit();
        return true;
    } catch (Throwable $erro) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $erro;
    }
}

function relatorioHistorico(PDO $pdo, int $usuario, string $lista, string $tipo, int $pagina, bool $admin = false): array
{
    $limite = RELATORIOS_POR_PAGINA + 1;
    $inicio = ($pagina - 1) * RELATORIOS_POR_PAGINA;

    if ($lista === 'recebidos') {
        $params = [$usuario];
        $where = 'r.enviado_em IS NOT NULL AND NOT EXISTS (SELECT 1 FROM Relatorio_Arquivado ra WHERE ra.id_relatorio = r.id_relatorio AND ra.id_user = ?)';
        if ($tipo !== '') {
            $where .= ' AND r.tipo = ?';
            $params[] = $tipo;
        }
        $stmt = $pdo->prepare(
            "SELECT r.id_relatorio, r.nome_autor, r.tipo, r.total_registros, r.criado_em, r.enviado_em, r.lido, NULL AS arquivado_em
             FROM Relatorio r
             WHERE $where
             ORDER BY r.enviado_em DESC, r.id_relatorio DESC
             LIMIT $limite OFFSET $inicio"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($lista === 'arquivados') {
        $params = [$usuario];
        $where = 'r.enviado_em IS NOT NULL';
        if ($tipo !== '') {
            $where .= ' AND r.tipo = ?';
            $params[] = $tipo;
        }
        $stmt = $pdo->prepare(
            "SELECT r.id_relatorio, r.nome_autor, r.tipo, r.total_registros, r.criado_em, r.enviado_em, r.lido, ra.arquivado_em
             FROM Relatorio r
             INNER JOIN Relatorio_Arquivado ra ON ra.id_relatorio = r.id_relatorio AND ra.id_user = ?
             WHERE $where
             ORDER BY ra.arquivado_em DESC, r.id_relatorio DESC
             LIMIT $limite OFFSET $inicio"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($admin) {
        $stmt = $pdo->prepare(
            "SELECT r.id_relatorio, r.nome_autor, r.tipo, r.total_registros, r.criado_em, r.enviado_em, r.lido, NULL AS arquivado_em
             FROM Relatorio r
             WHERE r.tipo = 'gerencial'
             ORDER BY r.criado_em DESC, r.id_relatorio DESC
             LIMIT $limite OFFSET $inicio"
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $params = [$usuario];
    $where = 'r.id_autor = ?';
    if ($tipo !== '') {
        $where .= ' AND r.tipo = ?';
        $params[] = $tipo;
    }
    $stmt = $pdo->prepare(
        "SELECT r.id_relatorio, r.nome_autor, r.tipo, r.total_registros, r.criado_em, r.enviado_em, r.lido, NULL AS arquivado_em
         FROM Relatorio r
         WHERE $where
         ORDER BY r.id_relatorio DESC
         LIMIT $limite OFFSET $inicio"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
