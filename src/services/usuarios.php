<?php
declare(strict_types=1);

/** Registra apenas o método de uma autenticação concluída com sucesso. */
function registrarFormaLogin(PDO $pdo, int $usuarioId, string $forma): void
{
    if (!in_array($forma, ['google', 'teste', 'sigaa', 'visitante'], true)) {
        throw new InvalidArgumentException('Forma de login inválida.');
    }
    $pdo->prepare("UPDATE Usuario SET cadastro_sigaa = IF(:sigaa = 'sigaa', 1, cadastro_sigaa), forma_login = :forma WHERE id_user = :id")
        ->execute(['sigaa' => $forma, 'forma' => $forma, 'id' => $usuarioId]);
}

/** Cria uma conta de visitante isolada no ambiente local/demonstração usando o mesmo schema. */
function criarUsuarioVisitante(PDO $pdo): array
{
    $codigo = bin2hex(random_bytes(6));
    $login = 'visitante-' . $codigo;
    $nome = 'Visitante';
    $pdo->prepare(
        "INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil, forma_login, email_verificado_em, nome_confirmado_em, cadastro_sigaa, bloqueado)
         VALUES (:nome, :login, :hash, 'estudante', 'visitante', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, 0)"
    )->execute([
        'nome' => $nome,
        'login' => $login,
        'hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
    ]);
    $id = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare('SELECT * FROM Usuario WHERE id_user = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Não foi possível criar o acesso de visitante.');
    }
    return $row;
}

/** Permite ao usuário do ambiente local escolher e associar seu perfil entre Aluno e Laboratorista. */
function definirPerfilVisitanteLocal(PDO $pdo, int $usuarioId, string $novoPerfil, string $ip = ''): array
{
    if (!in_array($novoPerfil, ['estudante', 'laboratorista'], true)) {
        throw new InvalidArgumentException('Selecione um perfil válido (Aluno ou Laboratorista).');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM Usuario WHERE id_user = :id FOR UPDATE');
        $stmt->execute(['id' => $usuarioId]);
        $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$usuario || (int) $usuario['bloqueado'] !== 0) {
            throw new RuntimeException('Sua conta não está disponível.');
        }
        if ($usuario['tipo_perfil'] === 'admin') {
            $pdo->commit();
            return $usuario;
        }
        $anterior = (string) $usuario['tipo_perfil'];
        if ($anterior !== $novoPerfil) {
            $pdo->prepare('UPDATE Usuario SET tipo_perfil = :perfil WHERE id_user = :id')
                ->execute(['perfil' => $novoPerfil, 'id' => $usuarioId]);
            $pdo->prepare(
                "INSERT INTO Log_Auditoria (id_user, origem_ip, acao, tabela_afetada, detalhes_json)
                 VALUES (:ator, :ip, 'escolher_perfil_local', 'Usuario', :detalhes)"
            )->execute([
                'ator' => $usuarioId,
                'ip' => $ip !== '' ? $ip : null,
                'detalhes' => json_encode([
                    'perfil_anterior' => $anterior,
                    'perfil_novo' => $novoPerfil,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            $usuario['tipo_perfil'] = $novoPerfil;
        }
        $pdo->commit();
        return $usuario;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function usuarioOrigemAcesso(array $usuario): string
{
    return match (strtolower(trim((string) ($usuario['forma_login'] ?? '')))) {
        'google' => 'Google',
        'sigaa' => 'SIGAA',
        'teste', 'local' => 'Local',
        'visitante' => 'Visitante',
        default => !empty($usuario['google_sub']) ? 'Google'
            : (!empty($usuario['cadastro_sigaa']) ? 'SIGAA' : 'Origem não registrada'),
    };
}

function usuarioOrdemSituacao(array $usuario, bool $bloqueioAutomatico): int
{
    if ((int) $usuario['bloqueado'] === 1) return 2;
    return (int) ($usuario['pre_bloqueado_manual'] ?? 0) === 1 || $bloqueioAutomatico ? 1 : 0;
}

/** A autenticação identifica o usuário; somente o administrador define seu perfil. */
function sincronizarUsuario(PDO $pdo, ?array $usuario, string $login, string $nome): array
{
    if ($usuario) {
        $pdo->prepare('UPDATE Usuario SET nome = :nome WHERE id_user = :id')
            ->execute(['nome' => $nome, 'id' => $usuario['id_user']]);
        $usuario['nome'] = $nome;
        return $usuario;
    }

    $pdo->prepare(
        "INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil, bloqueado)
         VALUES (:nome, :login, :hash, 'estudante', 0)"
    )->execute([
        'nome' => $nome,
        'login' => $login,
        'hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
    ]);

    return [
        'id_user' => (int) $pdo->lastInsertId(),
        'nome' => $nome,
        'login' => $login,
        'tipo_perfil' => 'estudante',
        'bloqueado' => 0,
    ];
}

/** Atualização e auditoria são gravadas juntas; sessões consultam este valor no próximo acesso. */
function alterarPerfilUsuario(PDO $pdo, int $atorId, int $usuarioId, string $novoPerfil, string $ip): void
{
    if (!in_array($novoPerfil, ['estudante', 'laboratorista', 'admin'], true)) {
        throw new InvalidArgumentException('Selecione um perfil válido.');
    }

    $pdo->beginTransaction();
    try {
        // Serializa mudanças entre administradores e revalida o autor após obter o bloqueio.
        $stmt = $pdo->prepare(
            "SELECT id_user, tipo_perfil, bloqueado FROM Usuario
             WHERE removido_em IS NULL AND (tipo_perfil = 'admin' OR id_user IN (:ator, :usuario))
             ORDER BY id_user FOR UPDATE"
        );
        $stmt->execute(['ator' => $atorId, 'usuario' => $usuarioId]);
        $usuarios = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $usuarios[(int) $row['id_user']] = $row;
        }

        $ator = $usuarios[$atorId] ?? null;
        $usuario = $usuarios[$usuarioId] ?? null;
        if (!$ator || $ator['tipo_perfil'] !== 'admin' || (int) $ator['bloqueado'] !== 0) {
            throw new RuntimeException('Somente administradores ativos podem alterar perfis.');
        }
        if (!$usuario) {
            throw new InvalidArgumentException('Usuário não encontrado.');
        }
        if ($usuario['tipo_perfil'] === $novoPerfil) {
            $pdo->commit();
            return;
        }
        if ($atorId === $usuarioId) {
            throw new InvalidArgumentException('Peça a outro administrador para alterar o seu perfil.');
        }

        $pdo->prepare('UPDATE Usuario SET tipo_perfil = :perfil WHERE id_user = :id')
            ->execute(['perfil' => $novoPerfil, 'id' => $usuarioId]);
        $pdo->prepare(
            "INSERT INTO Log_Auditoria (id_user, origem_ip, acao, tabela_afetada, detalhes_json)
             VALUES (:ator, :ip, 'alterar_perfil', 'Usuario', :detalhes)"
        )->execute([
            'ator' => $atorId,
            'ip' => $ip,
            'detalhes' => json_encode([
                'id_usuario' => $usuarioId,
                'perfil_anterior' => $usuario['tipo_perfil'],
                'perfil_novo' => $novoPerfil,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
