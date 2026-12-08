<?php
declare(strict_types=1);

require_once __DIR__ . '/schema_compat.php';
require_once __DIR__ . '/email_envio.php';
require_once __DIR__ . '/email_template.php';
require_once __DIR__ . '/url_imagem.php';

function atrasoListarColunas(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare('
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
    ');
    $stmt->execute(['table' => $table]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function atrasoGarantirEstrutura(PDO $pdo): void
{
    static $pronto = false;
    if ($pronto || $pdo->inTransaction()) {
        return;
    }

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS Pedido_Atraso_Nota (
            id_nota INT NOT NULL AUTO_INCREMENT,
            id_pedido INT NOT NULL,
            id_user INT NOT NULL,
            id_laboratorista INT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT "aguardando-aluno",
            obrigatoria TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id_nota),
            KEY idx_pan_pedido_status (id_pedido, status),
            KEY idx_pan_user_status (id_user, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS Pedido_Atraso_Mensagem (
            id_msg INT NOT NULL AUTO_INCREMENT,
            id_nota INT NOT NULL,
            autor_tipo VARCHAR(20) NOT NULL,
            mensagem TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id_msg),
            KEY idx_pam_nota_data (id_nota, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ');

    garantirColunasTabela($pdo, 'Notificacao', [
        'id_pedido' => 'INT NULL',
        'id_nota_atraso' => 'INT NULL',
        'requer_resposta' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'resposta_pendente' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ]);

    garantirColunasTabela($pdo, 'Pedido_Atraso_Nota', [
        'aviso_automatico_enviado' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'email_automatico_enviado' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'email_automatico_enviado_em' => 'DATETIME NULL',
        'email_automatico_destino' => 'VARCHAR(255) NULL',
        'email_automatico_assunto' => 'VARCHAR(255) NULL',
        'email_automatico_erro' => 'VARCHAR(255) NULL',
        'email_automatico_texto' => 'TEXT NULL',
    ]);

    $pronto = true;
}

function atrasoInferirPrazoDias(?string $obs): int
{
    $obs = trim((string) $obs);
    if (!preg_match('/Prazo solicitado pelo estudante:\s*([^\.]+)(?:\.|$)/u', $obs, $m)) {
        return 0;
    }

    $prazoTxt = mb_strtolower(trim((string) ($m[1] ?? '')), 'UTF-8');
    if (str_contains($prazoTxt, '1 a 3')) {
        return 3;
    }
    if (str_contains($prazoTxt, '3 a 5')) {
        return 5;
    }
    if (str_contains($prazoTxt, '3 a 7')) {
        return 7;
    }
    if (str_contains($prazoTxt, 'teste')) {
        return -1;
    }
    return 0;
}

function atrasoFormatarPrazoSolicitado(?string $obs, ?string $devolucao): string
{
    $obs = trim((string) $obs);
    if (preg_match('/Prazo solicitado pelo estudante:\s*([^\.]+)(?:\.|$)/u', $obs, $m)) {
        return trim($m[1]);
    }
    if (!empty($devolucao)) {
        try {
            $dt = new DateTimeImmutable($devolucao);
            return 'Até ' . $dt->format('d/m/Y');
        } catch (Throwable) {
            return 'Não informado';
        }
    }
    return 'Não informado';
}

function atrasoCalcularSituacaoPedido(array $pedido, ?DateTimeImmutable $hoje = null): array
{
    $tz = new DateTimeZone('America/Sao_Paulo');
    $hoje = $hoje ?? new DateTimeImmutable('today', $tz);
    $statusPedido = (string) ($pedido['status_pedido'] ?? '');
    $dataPrevistaRaw = trim((string) ($pedido['data_devolucao_prevista'] ?? ''));
    $dataCriacaoRaw = trim((string) ($pedido['data_criacao_raw'] ?? ''));
    $obsPrazo = (string) ($pedido['obs_laboratorista'] ?? '');

    $statusAtivoAtraso = in_array($statusPedido, ['em-andamento', 'em-atraso', 'renovacao-solicitada'], true);
    $atrasado = ($statusPedido === 'em-atraso');
    $diasAtraso = 0;
    $dataLimite = null;

    if ($statusAtivoAtraso && $dataPrevistaRaw !== '' && !str_starts_with($dataPrevistaRaw, '0000-00-00')) {
        $isoPrev = substr($dataPrevistaRaw, 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $isoPrev)) {
            $dataLimite = DateTimeImmutable::createFromFormat('!Y-m-d', $isoPrev, $tz) ?: null;
        } else {
            try {
                $dataLimite = (new DateTimeImmutable($dataPrevistaRaw, $tz))->setTime(0, 0, 0);
            } catch (Throwable) {
                $dataLimite = null;
            }
        }
    }

    if ($statusAtivoAtraso && $dataLimite === null && $dataCriacaoRaw !== '' && !str_starts_with($dataCriacaoRaw, '0000-00-00')) {
        $diasPrazo = atrasoInferirPrazoDias($obsPrazo);
        if ($diasPrazo !== 0) {
            try {
                $criadoBase = (new DateTimeImmutable(substr($dataCriacaoRaw, 0, 10), $tz))->setTime(0, 0, 0);
                $dataLimite = $criadoBase->modify(($diasPrazo > 0 ? '+' : '') . $diasPrazo . ' days');
            } catch (Throwable) {
                $dataLimite = null;
            }
        }
    }

    if ($statusAtivoAtraso && $dataLimite !== null && $hoje > $dataLimite) {
        $atrasado = true;
        $diasAtraso = (int) $dataLimite->diff($hoje)->days;
    }

    return [
        'atrasado' => $atrasado,
        'dias_atraso' => $diasAtraso,
        'data_limite' => $dataLimite,
        'data_devolucao_br' => $dataLimite !== null ? $dataLimite->format('d/m/Y') : 'Não informada',
        'prazo_solicitado' => atrasoFormatarPrazoSolicitado($obsPrazo, $dataPrevistaRaw !== '' ? $dataPrevistaRaw : null),
    ];
}

function atrasoMensagemNotificacaoInterna(string $nomeAluno, string $numeroPedido, string $dataDevolucaoBr, int $diasAtraso): string
{
    $primeiro = emailPrimeiroNome($nomeAluno);
    $saudacao = $primeiro !== '' ? "Olá, {$primeiro}." : 'Olá.';
    $num = ltrim(trim($numeroPedido), '#');
    $refPedido = $num !== '' ? "Pedido #{$num}" : 'seu pedido';
    $tempo = $diasAtraso > 0
        ? ($diasAtraso === 1 ? '1 dia de atraso' : "{$diasAtraso} dias de atraso")
        : 'devolução em atraso';
    $trechoData = ($dataDevolucaoBr !== '' && mb_strtolower($dataDevolucaoBr, 'UTF-8') !== 'não informada')
        ? " (prazo previsto: {$dataDevolucaoBr})"
        : '';

    return "{$saudacao} O {$refPedido} está com {$tempo}{$trechoData}. Sua conta foi bloqueada automaticamente para novos pedidos e só será desbloqueada após a devolução dos materiais no laboratório.";
}

function atrasoInserirNotificacaoInterna(
    PDO $pdo,
    array $notCols,
    int $idUser,
    int $idPedido,
    int $idNota,
    string $mensagem
): void {
    if (!in_array('id_user', $notCols, true) || !in_array('mensagem', $notCols, true)) {
        return;
    }

    $fields = ['id_user', 'mensagem'];
    $values = [':id_user', ':mensagem'];
    $params = [
        'id_user' => $idUser,
        'mensagem' => $mensagem,
    ];

    if (in_array('titulo', $notCols, true)) {
        $fields[] = 'titulo';
        $values[] = ':titulo';
        $params['titulo'] = 'Devolução em atraso · Conta bloqueada';
    }
    if (in_array('tipo', $notCols, true)) {
        $fields[] = 'tipo';
        $values[] = ':tipo';
        $params['tipo'] = 'automatica';
    }
    if (in_array('humor', $notCols, true)) {
        $fields[] = 'humor';
        $values[] = ':humor';
        $params['humor'] = 'triste';
    }
    if (in_array('id_pedido', $notCols, true)) {
        $fields[] = 'id_pedido';
        $values[] = ':id_pedido';
        $params['id_pedido'] = $idPedido;
    }
    if (in_array('id_nota_atraso', $notCols, true)) {
        $fields[] = 'id_nota_atraso';
        $values[] = ':id_nota_atraso';
        $params['id_nota_atraso'] = $idNota;
    }
    if (in_array('requer_resposta', $notCols, true)) {
        $fields[] = 'requer_resposta';
        $values[] = '0';
    }
    if (in_array('resposta_pendente', $notCols, true)) {
        $fields[] = 'resposta_pendente';
        $values[] = '0';
    }
    if (in_array('lida', $notCols, true)) {
        $fields[] = 'lida';
        $values[] = '0';
    }
    if (in_array('data', $notCols, true)) {
        $fields[] = 'data';
        $values[] = 'NOW()';
    } elseif (in_array('data_criacao', $notCols, true)) {
        $fields[] = 'data_criacao';
        $values[] = 'NOW()';
    }

    $sql = sprintf(
        'INSERT INTO Notificacao (%s) VALUES (%s)',
        implode(', ', $fields),
        implode(', ', $values)
    );
    $pdo->prepare($sql)->execute($params);
}

function atrasoBuscarItensPedido(PDO $pdo, int $idPedido): array
{
    $itens = [];
    try {
        $itemCols = atrasoListarColunas($pdo, 'Item_Pedido');
        if ($itemCols === []) {
            return [];
        }
        $qtdCol = in_array('qtd_aprovada', $itemCols, true)
            ? 'COALESCE(ip.qtd_aprovada, ip.qtd_solicitada)'
            : 'ip.qtd_solicitada';
        $stmt = $pdo->prepare("
            SELECT c.nome AS nome, {$qtdCol} AS qtd
            FROM Item_Pedido ip
            INNER JOIN Componente c ON c.id_comp = ip.id_comp
            WHERE ip.id_pedido = :id_pedido
            ORDER BY c.nome ASC
        ");
        $stmt->execute(['id_pedido' => $idPedido]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $itens[] = [
                'nome' => trim((string) ($row['nome'] ?? 'Componente')),
                'qtd' => max(1, (int) ($row['qtd'] ?? 1)),
            ];
        }
    } catch (Throwable) {
        return [];
    }
    return $itens;
}

function atrasoFormatarDataHoraBr(?string $raw): string
{
    $raw = trim((string) $raw);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($raw, new DateTimeZone('America/Sao_Paulo'));
        return $dt->format('d/m/Y \à\s H:i');
    } catch (Throwable) {
        return $raw;
    }
}

/**
 * Carrega a situação de atraso de um pedido e garante, de forma idempotente,
 * o registro da notificação interna e o disparo automático do e-mail de bloqueio.
 */
function atrasoProcessarPedido(
    PDO $pdo,
    int $idPedido,
    int $idLabAtor = 0,
    bool $forcarReenvioEmail = false
): array {
    atrasoGarantirEstrutura($pdo);

    $pedidoCols = atrasoListarColunas($pdo, 'Pedido');
    $usuarioCols = atrasoListarColunas($pdo, 'Usuario');
    $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
        : (in_array('status', $pedidoCols, true) ? 'status' : null);
    if ($statusCol === null || $idPedido <= 0) {
        return ['ok' => false, 'status_http' => 400, 'erro' => 'Parâmetros inválidos'];
    }

    $numeroCol = in_array('numero_pedido', $pedidoCols, true) ? 'p.numero_pedido' : 'p.id_pedido';
    $respCol = in_array('id_laboratorista_responsavel', $pedidoCols, true) ? 'p.id_laboratorista_responsavel' : 'NULL';
    $fluxoCol = in_array('fluxo_livre_laboratoristas', $pedidoCols, true) ? 'p.fluxo_livre_laboratoristas' : '0';
    $obsCol = in_array('obs_laboratorista', $pedidoCols, true) ? 'p.obs_laboratorista' : 'NULL';
    $dataCriacaoCol = in_array('data_criacao', $pedidoCols, true) ? 'p.data_criacao'
        : (in_array('data', $pedidoCols, true) ? 'p.data' : 'NULL');

    $devolucaoCol = 'NULL';
    foreach (['data_devolucao_prevista', 'data_retirada_prevista', 'data_entrega'] as $candidate) {
        if (in_array($candidate, $pedidoCols, true)) {
            $devolucaoCol = 'p.' . $candidate;
            break;
        }
    }

    $emailCol = in_array('email', $usuarioCols, true) ? 'u.email' : 'NULL';
    $fotoCol = in_array('foto_perfil', $usuarioCols, true) ? 'u.foto_perfil' : 'NULL';

    $stmtPedido = $pdo->prepare("
        SELECT
            p.id_pedido,
            {$numeroCol} AS numero_pedido,
            p.id_user,
            u.nome AS nome_aluno,
            {$fotoCol} AS foto_aluno,
            {$emailCol} AS email_aluno,
            p.{$statusCol} AS status_pedido,
            {$respCol} AS id_laboratorista_responsavel,
            {$fluxoCol} AS fluxo_livre_laboratoristas,
            {$obsCol} AS obs_laboratorista,
            {$devolucaoCol} AS data_devolucao_prevista,
            {$dataCriacaoCol} AS data_criacao_raw
        FROM Pedido p
        INNER JOIN Usuario u ON u.id_user = p.id_user
        WHERE p.id_pedido = :id
        LIMIT 1
    ");
    $stmtPedido->execute(['id' => $idPedido]);
    $pedido = $stmtPedido->fetch(PDO::FETCH_ASSOC);

    if (!$pedido) {
        return ['ok' => false, 'status_http' => 404, 'erro' => 'Pedido não encontrado'];
    }

    $situacao = atrasoCalcularSituacaoPedido($pedido);
    $atrasado = (bool) $situacao['atrasado'];
    $diasAtraso = (int) $situacao['dias_atraso'];
    $dataDevolucaoBr = (string) $situacao['data_devolucao_br'];
    $prazoSolicitado = (string) $situacao['prazo_solicitado'];

    $numRaw = (int) ($pedido['numero_pedido'] ?? $pedido['id_pedido']);
    $numeroFmt = sprintf('%03d', $numRaw);
    $nomeAluno = trim((string) ($pedido['nome_aluno'] ?? 'Estudante'));
    $emailAluno = trim((string) ($pedido['email_aluno'] ?? ''));
    $itens = atrasoBuscarItensPedido($pdo, $idPedido);

    $dadosTemplate = [
        'nome' => $nomeAluno,
        'numero_pedido' => $numeroFmt,
        'data_devolucao' => $dataDevolucaoBr,
        'dias_atraso' => $diasAtraso,
        'itens' => $itens,
    ];
    $assuntoEmail = emailAssuntoPedidoAtrasado($numeroFmt);
    $textoEmail = emailTextoPedidoAtrasado($dadosTemplate);
    $htmlEmail = emailHtmlPedidoAtrasado($dadosTemplate);
    $msgInterna = atrasoMensagemNotificacaoInterna($nomeAluno, $numeroFmt, $dataDevolucaoBr, $diasAtraso);

    $stmtNota = $pdo->prepare('
        SELECT *
        FROM Pedido_Atraso_Nota
        WHERE id_pedido = :id_pedido
        ORDER BY id_nota DESC
        LIMIT 1
    ');
    $stmtNota->execute(['id_pedido' => $idPedido]);
    $notaAtual = $stmtNota->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($atrasado) {
        $notCols = atrasoListarColunas($pdo, 'Notificacao');

        $transacaoPropria = !$pdo->inTransaction();
        if ($transacaoPropria) {
            $pdo->beginTransaction();
        }
        try {
            $stmtLock = $pdo->prepare('
                SELECT *
                FROM Pedido_Atraso_Nota
                WHERE id_pedido = :id_pedido
                ORDER BY id_nota DESC
                LIMIT 1
                FOR UPDATE
            ');
            $stmtLock->execute(['id_pedido' => $idPedido]);
            $notaAtual = $stmtLock->fetch(PDO::FETCH_ASSOC) ?: null;

            if (!$notaAtual) {
                $pdo->prepare('
                    INSERT INTO Pedido_Atraso_Nota (
                        id_pedido, id_user, id_laboratorista, status, obrigatoria,
                        aviso_automatico_enviado, email_automatico_enviado,
                        email_automatico_assunto, email_automatico_texto
                    ) VALUES (
                        :id_pedido, :id_user, :id_lab, "aguardando-aluno", 1,
                        1, 0, :assunto, :texto
                    )
                ')->execute([
                    'id_pedido' => $idPedido,
                    'id_user' => (int) $pedido['id_user'],
                    'id_lab' => max(0, $idLabAtor),
                    'assunto' => $assuntoEmail,
                    'texto' => $textoEmail,
                ]);
                $idNota = (int) $pdo->lastInsertId();

                $pdo->prepare('
                    INSERT INTO Pedido_Atraso_Mensagem (id_nota, autor_tipo, mensagem)
                    VALUES (:id_nota, "sistema", :mensagem)
                ')->execute([
                    'id_nota' => $idNota,
                    'mensagem' => $msgInterna,
                ]);

                atrasoInserirNotificacaoInterna(
                    $pdo,
                    $notCols,
                    (int) $pedido['id_user'],
                    $idPedido,
                    $idNota,
                    $msgInterna
                );
            } else {
                $idNota = (int) $notaAtual['id_nota'];
                $avisoAutoEnviado = (int) ($notaAtual['aviso_automatico_enviado'] ?? 0) === 1;
                if (!$avisoAutoEnviado) {
                    $pdo->prepare('
                        INSERT INTO Pedido_Atraso_Mensagem (id_nota, autor_tipo, mensagem)
                        VALUES (:id_nota, "sistema", :mensagem)
                    ')->execute([
                        'id_nota' => $idNota,
                        'mensagem' => $msgInterna,
                    ]);

                    atrasoInserirNotificacaoInterna(
                        $pdo,
                        $notCols,
                        (int) $pedido['id_user'],
                        $idPedido,
                        $idNota,
                        $msgInterna
                    );

                    $pdo->prepare('
                        UPDATE Pedido_Atraso_Nota
                        SET aviso_automatico_enviado = 1,
                            email_automatico_assunto = COALESCE(NULLIF(email_automatico_assunto, ""), :assunto),
                            email_automatico_texto = COALESCE(NULLIF(email_automatico_texto, ""), :texto),
                            updated_at = NOW()
                        WHERE id_nota = :id_nota
                    ')->execute([
                        'assunto' => $assuntoEmail,
                        'texto' => $textoEmail,
                        'id_nota' => $idNota,
                    ]);
                } elseif (empty($notaAtual['email_automatico_texto']) || empty($notaAtual['email_automatico_assunto'])) {
                    $pdo->prepare('
                        UPDATE Pedido_Atraso_Nota
                        SET email_automatico_assunto = :assunto,
                            email_automatico_texto = :texto
                        WHERE id_nota = :id_nota
                    ')->execute([
                        'assunto' => $assuntoEmail,
                        'texto' => $textoEmail,
                        'id_nota' => $idNota,
                    ]);
                }
            }

            if ($transacaoPropria && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($transacaoPropria && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $stmtNota->execute(['id_pedido' => $idPedido]);
        $notaAtual = $stmtNota->fetch(PDO::FETCH_ASSOC) ?: null;

        /* ── Disparo idempotente do e-mail automático de bloqueio por atraso ── */
        if ($notaAtual) {
            $idNota = (int) $notaAtual['id_nota'];
            $estadoEmail = (int) ($notaAtual['email_automatico_enviado'] ?? 0);

            if ($emailAluno !== '' && filter_var($emailAluno, FILTER_VALIDATE_EMAIL)) {
                $podeTentar = ($estadoEmail === 0)
                    || ($forcarReenvioEmail && $estadoEmail !== 1);

                if ($podeTentar) {
                    $sqlClaim = '
                        UPDATE Pedido_Atraso_Nota
                        SET email_automatico_enviado = 2,
                            email_automatico_destino = :dest,
                            email_automatico_assunto = :assunto,
                            email_automatico_texto = :texto,
                            email_automatico_erro = NULL,
                            updated_at = NOW()
                        WHERE id_nota = :id_nota
                          AND (
                              email_automatico_enviado = 0
                              OR (email_automatico_enviado = 2 AND updated_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE))
                          )
                    ';
                    $stmtClaim = $pdo->prepare($sqlClaim);
                    $stmtClaim->execute([
                        'dest' => $emailAluno,
                        'assunto' => $assuntoEmail,
                        'texto' => $textoEmail,
                        'id_nota' => $idNota,
                    ]);

                    if ($stmtClaim->rowCount() === 1) {
                        try {
                            enviarEmailConta(
                                $emailAluno,
                                $assuntoEmail,
                                $textoEmail,
                                $htmlEmail,
                                emailRecursosVisuais()
                            );
                            $pdo->prepare('
                                UPDATE Pedido_Atraso_Nota
                                SET email_automatico_enviado = 1,
                                    email_automatico_enviado_em = NOW(),
                                    email_automatico_erro = NULL,
                                    updated_at = NOW()
                                WHERE id_nota = :id_nota
                            ')->execute(['id_nota' => $idNota]);
                        } catch (Throwable) {
                            $pdo->prepare('
                                UPDATE Pedido_Atraso_Nota
                                SET email_automatico_enviado = 0,
                                    email_automatico_erro = :erro,
                                    updated_at = NOW()
                                WHERE id_nota = :id_nota
                            ')->execute([
                                'erro' => 'Não foi possível entregar o e-mail automático no momento. Você pode tentar reenviar.',
                                'id_nota' => $idNota,
                            ]);
                        }
                    }
                }
            } elseif ($estadoEmail === 0) {
                $pdo->prepare('
                    UPDATE Pedido_Atraso_Nota
                    SET email_automatico_erro = :erro,
                        email_automatico_assunto = :assunto,
                        email_automatico_texto = :texto,
                        updated_at = NOW()
                    WHERE id_nota = :id_nota AND email_automatico_enviado = 0
                ')->execute([
                    'erro' => 'Estudante sem e-mail cadastrado no sistema.',
                    'assunto' => $assuntoEmail,
                    'texto' => $textoEmail,
                    'id_nota' => $idNota,
                ]);
            }

            $stmtNota->execute(['id_pedido' => $idPedido]);
            $notaAtual = $stmtNota->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }

    $mensagens = [];
    if ($notaAtual) {
        $stmtMensagens = $pdo->prepare('
            SELECT id_msg, autor_tipo, mensagem, created_at
            FROM Pedido_Atraso_Mensagem
            WHERE id_nota = :id_nota
            ORDER BY created_at ASC, id_msg ASC
        ');
        $stmtMensagens->execute(['id_nota' => (int) $notaAtual['id_nota']]);
        $mensagens = $stmtMensagens->fetchAll(PDO::FETCH_ASSOC);
    }

    $emailEnviadoFlag = (int) ($notaAtual['email_automatico_enviado'] ?? 0) === 1;
    $emailDestinoFinal = trim((string) ($notaAtual['email_automatico_destino'] ?? '')) ?: $emailAluno;
    $emailErro = trim((string) ($notaAtual['email_automatico_erro'] ?? ''));
    $emailAssuntoFinal = trim((string) ($notaAtual['email_automatico_assunto'] ?? '')) ?: $assuntoEmail;
    $emailTextoFinal = trim((string) ($notaAtual['email_automatico_texto'] ?? '')) ?: $textoEmail;
    $emailEnviadoEm = atrasoFormatarDataHoraBr($notaAtual['email_automatico_enviado_em'] ?? null);

    if ($emailEnviadoFlag) {
        $emailStatus = 'enviado';
    } elseif ($emailAluno === '' || !filter_var($emailAluno, FILTER_VALIDATE_EMAIL)) {
        $emailStatus = 'sem_email';
    } elseif ($emailErro !== '') {
        $emailStatus = 'erro';
    } else {
        $emailStatus = 'pendente';
    }

    return [
        'ok' => true,
        'atrasado' => $atrasado,
        'dias_atraso' => $diasAtraso,
        'id_pedido' => $idPedido,
        'numero_pedido' => $numeroFmt,
        'aluno' => [
            'id' => (int) $pedido['id_user'],
            'nome' => $nomeAluno,
            'primeiro_nome' => emailPrimeiroNome($nomeAluno),
            'foto' => resolverUrlImagem((string) ($pedido['foto_aluno'] ?? '')),
            'email' => $emailAluno,
        ],
        'prazo_solicitado' => $prazoSolicitado,
        'data_devolucao' => $dataDevolucaoBr,
        'itens' => $itens,
        'status_nota' => (string) ($notaAtual['status'] ?? ''),
        'email' => [
            'enviado' => $emailEnviadoFlag,
            'status' => $emailStatus,
            'enviado_em' => $emailEnviadoEm,
            'destino' => $emailDestinoFinal,
            'assunto' => $emailAssuntoFinal,
            'erro' => $emailErro,
            'texto' => $emailTextoFinal,
            'mensagem_interna' => $msgInterna,
        ],
        'mensagens' => $mensagens,
    ];
}

/**
 * Varre pedidos em atraso ainda sem e-mail automático enviado e dispara o comunicado
 * (respeitando limite por execução para nunca travar a navegação).
 */
function atrasoSincronizarPendentes(
    PDO $pdo,
    int $limite = 5,
    ?int $apenasIdUsuario = null,
    int $idLabAtor = 0
): array {
    $resultado = ['processados' => 0, 'enviados' => 0];
    if ($pdo->inTransaction()) {
        return $resultado;
    }

    atrasoGarantirEstrutura($pdo);

    $pedidoCols = atrasoListarColunas($pdo, 'Pedido');
    $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
        : (in_array('status', $pedidoCols, true) ? 'status' : null);
    if ($statusCol === null) {
        return $resultado;
    }

    $devolucaoCol = in_array('data_devolucao_prevista', $pedidoCols, true) ? 'data_devolucao_prevista' : null;
    $hoje = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');

    $condAtraso = "p.{$statusCol} = 'em-atraso'";
    $params = [];
    if ($devolucaoCol !== null) {
        $condAtraso .= " OR (p.{$statusCol} IN ('em-andamento', 'renovacao-solicitada') AND p.{$devolucaoCol} IS NOT NULL AND DATE(p.{$devolucaoCol}) < :hoje)";
        $params['hoje'] = $hoje;
    }

    $whereUser = '';
    if ($apenasIdUsuario !== null && $apenasIdUsuario > 0) {
        $whereUser = ' AND p.id_user = :id_user';
        $params['id_user'] = $apenasIdUsuario;
    }

    $lim = max(1, min(20, $limite));
    $sql = "
        SELECT p.id_pedido
        FROM Pedido p
        LEFT JOIN (
            SELECT pan1.id_pedido, pan1.aviso_automatico_enviado, pan1.email_automatico_enviado, pan1.email_automatico_erro
            FROM Pedido_Atraso_Nota pan1
            INNER JOIN (
                SELECT id_pedido, MAX(id_nota) AS max_id
                FROM Pedido_Atraso_Nota
                GROUP BY id_pedido
            ) panm ON panm.max_id = pan1.id_nota
        ) nota ON nota.id_pedido = p.id_pedido
        INNER JOIN Usuario u ON u.id_user = p.id_user
        WHERE ({$condAtraso})
          {$whereUser}
          AND (
              nota.id_pedido IS NULL
              OR COALESCE(nota.aviso_automatico_enviado, 0) = 0
              OR (
                  COALESCE(nota.email_automatico_enviado, 0) = 0
                  AND u.email IS NOT NULL
                  AND TRIM(u.email) <> ''
                  AND COALESCE(nota.email_automatico_erro, '') = ''
              )
          )
        ORDER BY p.id_pedido DESC
        LIMIT {$lim}
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($ids as $pid) {
        $pidInt = (int) $pid;
        if ($pidInt <= 0) {
            continue;
        }
        try {
            $res = atrasoProcessarPedido($pdo, $pidInt, $idLabAtor, false);
            $resultado['processados']++;
            if (!empty($res['email']['enviado'])) {
                $resultado['enviados']++;
            }
        } catch (Throwable) {
            /* Não interrompe os demais pedidos em caso de falha isolada */
        }
    }

    return $resultado;
}

/**
 * Encerra notas de atraso pendentes de um pedido após sua devolução,
 * garantindo desbloqueio automático do estudante (se não houver outro atraso).
 */
function atrasoResolverPorPedido(PDO $pdo, int $idPedido): void
{
    if ($idPedido <= 0) {
        return;
    }
    try {
        $stmtTbl = $pdo->prepare('
            SELECT 1
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "Pedido_Atraso_Nota"
            LIMIT 1
        ');
        $stmtTbl->execute();
        if (!$stmtTbl->fetchColumn()) {
            return;
        }
        $pdo->prepare('
            UPDATE Pedido_Atraso_Nota
            SET status = "resolvido", updated_at = NOW()
            WHERE id_pedido = :id_pedido AND status <> "resolvido"
        ')->execute(['id_pedido' => $idPedido]);
    } catch (Throwable) {
        /* Ignora se a tabela ainda não existir */
    }
}
