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
    $acesso = $admin ? '(id_autor = ? OR enviado_em IS NOT NULL)' : 'id_autor = ?';
    $stmt = $pdo->prepare(
        "SELECT id_relatorio, id_autor, nome_autor, tipo, filtros_json, conteudo_json, total_registros, criado_em, enviado_em, lido
         FROM Relatorio WHERE id_relatorio = ? AND $acesso"
    );
    $stmt->execute([$id, $usuario]);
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

function relatorioExcluir(PDO $pdo, int $id, int $usuario): bool
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT tipo, enviado_em FROM Relatorio WHERE id_relatorio = ? AND id_autor = ? FOR UPDATE');
        $stmt->execute([$id, $usuario]);
        $registro = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$registro || $registro['enviado_em'] !== null) {
            $pdo->rollBack();
            return false;
        }
        $pdo->prepare('DELETE FROM Relatorio_Pedido WHERE id_relatorio = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM Relatorio WHERE id_relatorio = ?')->execute([$id]);
        relatorioAuditar($pdo, $usuario, 'relatorio_excluido', ['id' => $id, 'tipo' => $registro['tipo']]);
        $pdo->commit();
        return true;
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}

function relatorioHistorico(PDO $pdo, int $usuario, bool $recebidos, string $tipo, int $pagina): array
{
    $params = $recebidos ? [] : [$usuario];
    $where = $recebidos ? 'enviado_em IS NOT NULL' : 'id_autor = ?';
    if ($tipo !== '') {
        $where .= ' AND tipo = ?';
        $params[] = $tipo;
    }
    $ordem = $recebidos ? 'enviado_em DESC, id_relatorio DESC' : 'id_relatorio DESC';
    $limite = RELATORIOS_POR_PAGINA + 1;
    $inicio = ($pagina - 1) * RELATORIOS_POR_PAGINA;
    $stmt = $pdo->prepare(
        "SELECT id_relatorio, nome_autor, tipo, total_registros, criado_em, enviado_em, lido FROM Relatorio
         WHERE $where ORDER BY $ordem LIMIT $limite OFFSET $inicio"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
