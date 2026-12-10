<?php
declare(strict_types=1);

require_once __DIR__ . '/foto_perfil.php';
require_once __DIR__ . '/pedidos_limites.php';

function removerUsuario(PDO $pdo, int $adminId, int $usuarioId, bool $total, string $ip): void
{
    if ($adminId === $usuarioId) {
        throw new DomainException('Peça a outro administrador para remover sua conta.');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id_user, tipo_perfil, bloqueado, removido_em, foto_perfil
            FROM Usuario WHERE id_user IN (?, ?) ORDER BY id_user FOR UPDATE');
        $stmt->execute([$adminId, $usuarioId]);
        $usuarios = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id_user');
        $admin = $usuarios[$adminId] ?? null;
        $usuario = $usuarios[$usuarioId] ?? null;
        if (!$admin || $admin['tipo_perfil'] !== 'admin' || (int) $admin['bloqueado'] !== 0 || $admin['removido_em'] !== null) {
            throw new DomainException('Somente administradores ativos podem remover contas.');
        }
        if (!$usuario) {
            throw new DomainException('Usuário não encontrado.');
        }
        if ($usuario['removido_em'] !== null) {
            if ($total) throw new DomainException('Esta conta já foi removida.');
            $pdo->commit();
            return;
        }

        if ($total) {
            $pdo->prepare('UPDATE Usuario SET removido_em = CURRENT_TIMESTAMP, bloqueado = 1,
                nome = ?, login = ?, hash_senha = ?, forma_login = NULL, google_sub = NULL,
                email = NULL, email_verificado_em = NULL, nome_confirmado_em = NULL, email_versao = 0,
                cadastro_sigaa = 0, matricula = NULL, turma = NULL, descricao = NULL, foto_perfil = NULL,
                preferencias_notific = NULL, pre_bloqueado_manual = 0, pre_bloqueio_motivo = NULL,
                pre_bloqueado_por_nome = NULL, pre_bloqueado_por_tipo = NULL, pre_bloqueado_em = NULL
                WHERE id_user = ?')->execute([
                    'Usuário removido #' . $usuarioId,
                    'removido-' . bin2hex(random_bytes(16)),
                    password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                    $usuarioId,
                ]);

            foreach (['Carrinho_Item', 'Notificacao', 'Email_Verificacao', 'Termo_Aceito', 'Relatorio_Arquivado', 'Log_Auditoria'] as $tabela) {
                $pdo->prepare("DELETE FROM {$tabela} WHERE id_user = ?")->execute([$usuarioId]);
            }
        } else {
            $pdo->prepare('UPDATE Usuario SET removido_em = CURRENT_TIMESTAMP, bloqueado = 1 WHERE id_user = ?')->execute([$usuarioId]);
        }

        $pdo->prepare('DELETE FROM Aviso_Usuario_Fixado WHERE id_user = ? OR id_admin = ?')->execute([$usuarioId, $usuarioId]);
        $statusPedido = $pdo->query("SHOW COLUMNS FROM Pedido LIKE 'status_pedido'")->fetchColumn() ? 'status_pedido' : 'status';
        $pdo->prepare("UPDATE Pedido SET fluxo_livre_laboratoristas = 1
            WHERE id_laboratorista_responsavel = ? AND fluxo_livre_laboratoristas = 0
            AND {$statusPedido} " . PEDIDOS_STATUS_ABERTOS_SQL)->execute([$usuarioId]);

        $pdo->prepare("INSERT INTO Log_Auditoria (id_user, origem_ip, acao, tabela_afetada, detalhes_json)
            VALUES (?, ?, 'remover_usuario', 'Usuario', ?)")->execute([
                $adminId, $ip !== '' ? $ip : null,
                json_encode(['id_usuario' => $usuarioId, 'exclusao_total' => $total], JSON_THROW_ON_ERROR),
            ]);
        $pdo->commit();
    } catch (Throwable $erro) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $erro;
    }

    if ($total) removerFotoPerfilAnterior($usuario['foto_perfil'], $usuarioId);
}
