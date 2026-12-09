<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin']);

require_once '../../src/config/database.php';
require_once '../../src/services/pedidos_historico.php';
require_once '../../src/services/estoque.php';
require_once '../../src/services/schema_compat.php';
require_once '../../src/services/atraso_email.php';

$authUser = $_SESSION['auth_user'] ?? [];
$laboratoristaId = (int) ($authUser['id'] ?? $authUser['id_user'] ?? 0);
$laboratoristaNome = trim((string) ($authUser['nome'] ?? 'Laboratorista'));
$laboratoristaPapel = trim((string) ($authUser['perfil'] ?? 'laboratorista'));
$agoraEmprestimo = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
$hojeEmprestimo = $agoraEmprestimo->format('Y-m-d');

/* ══════════════════════════════════════════
   HANDLER DE AÇÕES (POST — PRG pattern)
══════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirCsrfGeral();
    $action        = $_POST['action']        ?? '';
    $id_pedido     = (int) ($_POST['id_pedido'] ?? 0);
    $justificativa = mb_substr(trim($_POST['justificativa'] ?? ''), 0, 300, 'UTF-8');
    $redirectUrl   = './acessar.php';

    if ($id_pedido > 0) {
        try {
            $pdo = db();
            garantirTabelaPedidoHistorico($pdo);

            /* Garante colunas de posse do pedido (compatível com MariaDB e MySQL 8) */
            garantirColunasTabela($pdo, 'Pedido', [
                'id_laboratorista_responsavel' => 'INT NULL',
                'nome_laboratorista_responsavel' => 'VARCHAR(150) NULL',
                'fluxo_livre_laboratoristas' => 'TINYINT(1) NOT NULL DEFAULT 0',
            ]);
            $pdo->exec("CREATE TABLE IF NOT EXISTS Renovacao (
                id_renovacao INT NOT NULL AUTO_INCREMENT,
                id_pedido INT NOT NULL,
                nova_data DATE NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'pendente',
                motivo TEXT NULL,
                PRIMARY KEY (id_renovacao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            garantirColunasTabela($pdo, 'Renovacao', [
                'prazo_opcao' => 'VARCHAR(20) NULL',
                'justificativa' => 'TEXT NULL',
                'data_solicitada' => 'DATE NULL',
            ]);

            $getCols = static function (PDO $pdo, string $table): array {
                $stmt = $pdo->prepare('
                    SELECT COLUMN_NAME
                    FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
                ');
                $stmt->execute(['table' => $table]);
                return $stmt->fetchAll(PDO::FETCH_COLUMN);
            };

            $pedidoCols = $getCols($pdo, 'Pedido');
            $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
                : (in_array('status', $pedidoCols, true) ? 'status' : null);
            $updatedCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;
            $motivoCol = in_array('motivo_negacao', $pedidoCols, true) ? 'motivo_negacao' : null;
            $responsavelIdCol = in_array('id_laboratorista_responsavel', $pedidoCols, true) ? 'id_laboratorista_responsavel' : null;
            $responsavelNomeCol = in_array('nome_laboratorista_responsavel', $pedidoCols, true) ? 'nome_laboratorista_responsavel' : null;
            $fluxoLivreCol = in_array('fluxo_livre_laboratoristas', $pedidoCols, true) ? 'fluxo_livre_laboratoristas' : null;

            if ($statusCol === null) {
                throw new RuntimeException('Coluna de status do pedido não encontrada.');
            }

            $notCols = $getCols($pdo, 'Notificacao');

            $itemTable = null;
            $itemCols = [];
            foreach (['Item_Pedido', 'BemPedido'] as $candidate) {
                $cols = $getCols($pdo, $candidate);
                if (!empty($cols)) {
                    $itemTable = $candidate;
                    $itemCols = $cols;
                    break;
                }
            }

            $compCols = $getCols($pdo, 'Componente');
            $compQtdCol = in_array('qtd_disponivel', $compCols, true) ? 'qtd_disponivel' : null;
            $compStatusCol = in_array('status_atual', $compCols, true) ? 'status_atual' : null;

            /* Busca id_user do pedido para criar notificação */
            $getUserId = static function (PDO $pdo, int $id): ?int {
                $s = $pdo->prepare('SELECT id_user FROM Pedido WHERE id_pedido = :id');
                $s->execute(['id' => $id]);
                $row = $s->fetch();
                return $row ? (int) $row['id_user'] : null;
            };

            $setStatus = static function (
                PDO $pdo,
                int $id,
                string $status,
                string $statusCol,
                ?string $updatedCol,
                ?string $motivoCol = null,
                ?string $motivo = null,
                array $datas = []
            ): void {
                $sets = ["{$statusCol} = :status"];
                $params = ['status' => $status, 'id' => $id];

                if ($updatedCol !== null) {
                    $sets[] = "{$updatedCol} = NOW()";
                }
                if ($motivoCol !== null && $motivo !== null) {
                    $sets[] = "{$motivoCol} = :motivo";
                    $params['motivo'] = $motivo;
                }
                foreach ($datas as $campo => $data) {
                    $sets[] = "{$campo} = :{$campo}";
                    $params[$campo] = $data;
                }

                $sql = 'UPDATE Pedido SET ' . implode(', ', $sets) . ' WHERE id_pedido = :id';
                $pdo->prepare($sql)->execute($params);
            };

            /* Cria notificação para o estudante */
            $notify = static function (
                PDO $pdo,
                int $id_pedido,
                int $id_user,
                string $mensagem,
                string $tipo,
                array $notCols,
                string $humor = ''
            ): void {
                if (!in_array('id_user', $notCols, true) || !in_array('mensagem', $notCols, true)) {
                    return;
                }

                $fields = ['id_user', 'mensagem'];
                $values = [':id_user', ':mensagem'];
                $params = [
                    'id_user' => $id_user,
                    'mensagem' => $mensagem,
                ];

                if (in_array('id_pedido', $notCols, true)) {
                    $fields[] = 'id_pedido';
                    $values[] = ':id_pedido';
                    $params['id_pedido'] = $id_pedido;
                }
                if (in_array('titulo', $notCols, true)) {
                    $fields[] = 'titulo';
                    $values[] = ':titulo';
                    $params['titulo'] = 'Atualização do pedido';
                }
                if (in_array('tipo_notif', $notCols, true)) {
                    $fields[] = 'tipo_notif';
                    $values[] = ':tipo_notif';
                    $params['tipo_notif'] = $tipo;
                } elseif (in_array('tipo', $notCols, true)) {
                    $fields[] = 'tipo';
                    $values[] = ':tipo';
                    $params['tipo'] = 'automatica';
                }
                if ($humor !== '' && in_array('humor', $notCols, true)) {
                    $fields[] = 'humor';
                    $values[] = ':humor';
                    $params['humor'] = $humor;
                }
                if (in_array('lida', $notCols, true)) {
                    $fields[] = 'lida';
                    $values[] = '0';
                }
                if (in_array('data_criacao', $notCols, true)) {
                    $fields[] = 'data_criacao';
                    $values[] = 'NOW()';
                } elseif (in_array('data', $notCols, true)) {
                    $fields[] = 'data';
                    $values[] = 'NOW()';
                }

                $sql = sprintf(
                    'INSERT INTO Notificacao (%s) VALUES (%s)',
                    implode(', ', $fields),
                    implode(', ', $values)
                );
                $pdo->prepare($sql)->execute($params);
            };

            if (!in_array($action, ['assumir', 'liberar'], true)) {
                // A conferência e a mudança de estado usam a mesma linha travada.
                $pdo->beginTransaction();
                $stmtPedido = $pdo->prepare('SELECT * FROM Pedido WHERE id_pedido = :id FOR UPDATE');
                $stmtPedido->execute(['id' => $id_pedido]);
                $pedidoAtual = $stmtPedido->fetch();
                if (!$pedidoAtual || $laboratoristaId <= 0) {
                    throw new RuntimeException('pedido_bloqueado');
                }
                $responsavelAtualId = (int) ($pedidoAtual[$responsavelIdCol] ?? 0);
                $fluxoLivreAtual = (int) ($pedidoAtual[$fluxoLivreCol] ?? 0) === 1;
                if (!$fluxoLivreAtual && $responsavelAtualId !== $laboratoristaId) {
                    throw new RuntimeException('pedido_bloqueado');
                }
                $statusAtualPedido = $pedidoAtual[$statusCol];
                $uid = (int) $pedidoAtual['id_user'];
                $dataRetirada = $pedidoAtual['data_retirada_prevista'] ?? null;
                $dataDevolucao = $pedidoAtual['data_devolucao_prevista'] ?? null;
                $temPeriodo = $dataRetirada !== null && $dataDevolucao !== null;
                $retiradaValida = $temPeriodo ? max($dataRetirada, $hojeEmprestimo) : null;
                $periodoEncerrado = $temPeriodo && $retiradaValida >= $dataDevolucao;
            }

            $ajustarEstoque = static function (bool $reservar) use ($pdo, $id_pedido, $itemTable, $itemCols, $compQtdCol, $compStatusCol): void {
                $itemCompCol = in_array('id_comp', $itemCols, true) ? 'id_comp'
                    : (in_array('id_componente', $itemCols, true) ? 'id_componente' : null);
                $itemQtdCol = in_array('qtd_solicitada', $itemCols, true) ? 'qtd_solicitada'
                    : (in_array('quantidade', $itemCols, true) ? 'quantidade' : null);
                if (!$itemTable || !$compQtdCol || !$itemCompCol || !$itemQtdCol || !in_array('id_pedido', $itemCols, true)) {
                    throw new RuntimeException('schema_estoque');
                }
                $stmtItens = $pdo->prepare(
                    "SELECT {$itemCompCol} AS id_comp, SUM({$itemQtdCol}) AS qtd
                     FROM {$itemTable} WHERE id_pedido = :id GROUP BY {$itemCompCol} ORDER BY {$itemCompCol}"
                );
                $stmtItens->execute(['id' => $id_pedido]);
                $itensPedido = $stmtItens->fetchAll();
                if (!$itensPedido) {
                    if ($reservar) {
                        throw new RuntimeException('estoque_insuficiente');
                    }
                    return;
                }
                $statusConsulta = $compStatusCol ? "{$compStatusCol} AS status_atual" : "'disponivel' AS status_atual";
                $travarComp = $pdo->prepare("SELECT {$compQtdCol} AS qtd_disponivel, nivel_minimo, {$statusConsulta}
                    FROM Componente WHERE id_comp = :id FOR UPDATE");
                $sqlSaldo = "UPDATE Componente SET {$compQtdCol} = :saldo";
                if ($compStatusCol !== null) {
                    $sqlSaldo .= ", {$compStatusCol} = :disponibilidade";
                }
                $atualizarComp = $pdo->prepare($sqlSaldo . ' WHERE id_comp = :id');
                foreach ($itensPedido as $item) {
                    $idComp = (int) $item['id_comp'];
                    $qtd = (int) $item['qtd'];
                    $travarComp->execute(['id' => $idComp]);
                    $componente = $travarComp->fetch();
                    if (!$componente || $qtd <= 0 || ($reservar && $qtd > estoqueEmprestavel($componente))) {
                        throw new RuntimeException('estoque_insuficiente');
                    }
                    $saldo = (int) $componente['qtd_disponivel'] + ($reservar ? -$qtd : $qtd);
                    $params = ['id' => $idComp, 'saldo' => $saldo];
                    if ($compStatusCol !== null) {
                        $params['disponibilidade'] = $componente['status_atual'] === 'manutencao'
                            ? 'manutencao' : estoqueSituacao($saldo, (int) $componente['nivel_minimo']);
                    }
                    $atualizarComp->execute($params);
                }
            };

            switch ($action) {

                case 'assumir':
                    if ($responsavelIdCol === null) {
                        throw new RuntimeException('schema_responsavel');
                    }
                    if ($laboratoristaId <= 0) {
                        throw new RuntimeException('sessao_invalida');
                    }

                    $pdo->beginTransaction();

                    $selectLockAssumir = "SELECT {$responsavelIdCol} AS id_resp, {$statusCol} AS status_atual";
                    if ($fluxoLivreCol !== null) {
                        $selectLockAssumir .= ", {$fluxoLivreCol} AS fluxo_livre";
                    }
                    $selectLockAssumir .= ' FROM Pedido WHERE id_pedido = :id FOR UPDATE';

                    $stmtLockPedido = $pdo->prepare($selectLockAssumir);
                    $stmtLockPedido->execute(['id' => $id_pedido]);
                    $pedidoLock = $stmtLockPedido->fetch();

                    if (!$pedidoLock) {
                        throw new RuntimeException('pedido_nao_encontrado');
                    }

                    $idRespAtual = ((int) ($pedidoLock['id_resp'] ?? 0)) > 0 ? (int) $pedidoLock['id_resp'] : null;
                    $fluxoLivreLock = (int) ($pedidoLock['fluxo_livre'] ?? 0) === 1;
                    if ($fluxoLivreLock) {
                        if ($pdo->inTransaction()) {
                            $pdo->commit();
                        }
                        break;
                    }
                    if ($idRespAtual !== null && $idRespAtual !== $laboratoristaId) {
                        throw new RuntimeException('pedido_bloqueado');
                    }

                    $sets = ["{$responsavelIdCol} = :id_lab"];
                    $params = ['id_lab' => $laboratoristaId, 'id' => $id_pedido];

                    if ($responsavelNomeCol !== null) {
                        $sets[] = "{$responsavelNomeCol} = :nome_lab";
                        $params['nome_lab'] = $laboratoristaNome;
                    }
                    if ($updatedCol !== null) {
                        $sets[] = "{$updatedCol} = NOW()";
                    }

                    $sqlAssumir = 'UPDATE Pedido SET ' . implode(', ', $sets) . ' WHERE id_pedido = :id';
                    $pdo->prepare($sqlAssumir)->execute($params);

                    $uid = $getUserId($pdo, $id_pedido);
                    if ($uid && $idRespAtual === null) {
                        $notify(
                            $pdo,
                            $id_pedido,
                            $uid,
                            $laboratoristaNome . ' assumiu o atendimento do seu pedido. Aguarde a decisão.',
                            'pedido-aceito',
                            $notCols,
                            'feliz'
                        );
                        registrarHistoricoPedido(
                            $pdo,
                            $id_pedido,
                            (string) ($pedidoLock['status_atual'] ?? 'enviado'),
                            'Assumiu o atendimento do pedido para análise.',
                            $laboratoristaId,
                            $laboratoristaNome,
                            $laboratoristaPapel
                        );
                    }

                    if ($pdo->inTransaction()) {
                        $pdo->commit();
                    }
                    break;

                case 'liberar':
                    if ($responsavelIdCol === null) {
                        throw new RuntimeException('schema_responsavel');
                    }

                    $pdo->beginTransaction();

                    $selectLockLiberar = "SELECT {$responsavelIdCol} AS id_resp, {$statusCol} AS status_atual";
                    if ($fluxoLivreCol !== null) {
                        $selectLockLiberar .= ", {$fluxoLivreCol} AS fluxo_livre";
                    }
                    $selectLockLiberar .= ' FROM Pedido WHERE id_pedido = :id FOR UPDATE';

                    $stmtLockPedido = $pdo->prepare($selectLockLiberar);
                    $stmtLockPedido->execute(['id' => $id_pedido]);
                    $pedidoLock = $stmtLockPedido->fetch();

                    if (!$pedidoLock) {
                        throw new RuntimeException('pedido_nao_encontrado');
                    }

                    $idRespAtual = ((int) ($pedidoLock['id_resp'] ?? 0)) > 0 ? (int) $pedidoLock['id_resp'] : null;
                    if ($idRespAtual === null || $idRespAtual !== $laboratoristaId) {
                        throw new RuntimeException('pedido_bloqueado');
                    }

                    $sets = ["{$responsavelIdCol} = 0"];
                    $params = ['id' => $id_pedido];

                    if ($responsavelNomeCol !== null) {
                        $sets[] = "{$responsavelNomeCol} = NULL";
                    }
                    if ($fluxoLivreCol !== null) {
                        $sets[] = "{$fluxoLivreCol} = 1";
                    }
                    if ($updatedCol !== null) {
                        $sets[] = "{$updatedCol} = NOW()";
                    }

                    $sqlLiberar = 'UPDATE Pedido SET ' . implode(', ', $sets) . ' WHERE id_pedido = :id';
                    $pdo->prepare($sqlLiberar)->execute($params);

                    $selectConfere = "SELECT {$responsavelIdCol} AS id_resp";
                    if ($fluxoLivreCol !== null) {
                        $selectConfere .= ", {$fluxoLivreCol} AS fluxo_livre";
                    }
                    $selectConfere .= ' FROM Pedido WHERE id_pedido = :id LIMIT 1';

                    $stmtConfereLiberacao = $pdo->prepare($selectConfere);
                    $stmtConfereLiberacao->execute(['id' => $id_pedido]);
                    $rowConf = $stmtConfereLiberacao->fetch();
                    $idRespDepois = ((int) ($rowConf['id_resp'] ?? 0));
                    $fluxoLivreDepois = (int) ($rowConf['fluxo_livre'] ?? 0) === 1;
                    if ($idRespDepois > 0 || ($fluxoLivreCol !== null && !$fluxoLivreDepois)) {
                        throw new RuntimeException('falha_liberar');
                    }

                    registrarHistoricoPedido(
                        $pdo,
                        $id_pedido,
                        (string) ($pedidoLock['status_atual'] ?? 'enviado'),
                        'Liberou o atendimento do pedido para outros laboratoristas.',
                        $laboratoristaId,
                        $laboratoristaNome,
                        $laboratoristaPapel
                    );

                    if ($pdo->inTransaction()) {
                        $pdo->commit();
                    }
                    break;

                case 'aprovar':
                    /* Aprovação → muda status para em-separacao e notifica o estudante */
                    if ($statusAtualPedido === 'renovacao-solicitada') {
                        $stmtRen = $pdo->prepare('SELECT id_renovacao, prazo_opcao, data_solicitada FROM Renovacao WHERE id_pedido = :id_pedido AND status = "pendente" ORDER BY id_renovacao DESC LIMIT 1');
                        $stmtRen->execute(['id_pedido' => $id_pedido]);
                        $ren = $stmtRen->fetch();

                        $novaData = null;
                        if ($ren) {
                            $baseRenovacao = ($dataDevolucao !== null && $dataDevolucao > $hojeEmprestimo)
                                ? $dataDevolucao
                                : $hojeEmprestimo;
                            $prazoOpcao = (string) ($ren['prazo_opcao'] ?? '');
                            $dataSolicitada = trim((string) ($ren['data_solicitada'] ?? ''));
                            if ($prazoOpcao === '7+' && $dataSolicitada !== '' && $dataSolicitada > $baseRenovacao) {
                                $novaData = $dataSolicitada;
                            } else {
                                $diasMapa = ['1-3' => 3, '3-5' => 5, '3-7' => 7, '7+' => 7];
                                $diasExtra = $diasMapa[$prazoOpcao] ?? 3;
                                $novaData = (new DateTimeImmutable($baseRenovacao, new DateTimeZone('America/Sao_Paulo')))
                                    ->modify('+' . $diasExtra . ' days')
                                    ->format('Y-m-d');
                            }
                        }

                        $setsRen = ["{$statusCol} = 'em-andamento'"];
                        $paramsRen = ['id' => $id_pedido];
                        if ($updatedCol !== null) {
                            $setsRen[] = "{$updatedCol} = NOW()";
                        }
                        if ($novaData !== null && in_array('data_devolucao_prevista', $pedidoCols, true)) {
                            $setsRen[] = 'data_devolucao_prevista = :nova_data';
                            $paramsRen['nova_data'] = $novaData;
                        }

                        $pdo->prepare('UPDATE Pedido SET ' . implode(', ', $setsRen) . ' WHERE id_pedido = :id')->execute($paramsRen);

                        if ($ren) {
                            $pdo->prepare('UPDATE Renovacao SET status = "aprovada" WHERE id_renovacao = :id_renovacao')
                                ->execute(['id_renovacao' => (int) ($ren['id_renovacao'] ?? 0)]);
                        }

                        $msgAprovada = $novaData !== null
                            ? ('Proposta de extensão aprovada. Nova devolução prevista para ' . date('d/m/Y', strtotime($novaData)) . '.')
                            : 'Proposta de extensão aprovada.';
                        registrarHistoricoPedido(
                            $pdo,
                            $id_pedido,
                            'em-andamento',
                            $msgAprovada,
                            $laboratoristaId,
                            $laboratoristaNome,
                            $laboratoristaPapel
                        );

                        $uid = $getUserId($pdo, $id_pedido);
                        if ($uid) {
                            $msgNotifAprovada = $novaData !== null
                                ? ('Sua proposta de extensão foi aprovada. Nova data sugerida: ' . date('d/m/Y', strtotime($novaData)) . '.')
                                : 'Sua proposta de extensão foi aprovada.';
                            $notify($pdo, $id_pedido, $uid, $msgNotifAprovada, 'aprovado', $notCols, 'feliz');
                        }
                    } else {
                        if (!in_array($statusAtualPedido, ['pendente', 'enviado'], true)) {
                            throw new RuntimeException('situacao_pedido');
                        }
                        if ($periodoEncerrado) {
                            throw new RuntimeException('periodo_encerrado');
                        }
                        $ajustarEstoque(true);
                        $datas = $temPeriodo ? ['data_retirada_prevista' => $retiradaValida] : [];
                        $setStatus($pdo, $id_pedido, 'em-separacao', $statusCol, $updatedCol, null, null, $datas);

                        $mensagem = 'Pedido aprovado!';
                        if ($temPeriodo) {
                            $rotuloRetirada = $retiradaValida !== $dataRetirada
                                ? ' A retirada solicitada para ' . date('d/m/Y', strtotime($dataRetirada))
                                    . ' já passou. Nova previsão de retirada a partir de '
                                : ' Retirada prevista a partir de ';
                            $mensagem .= $rotuloRetirada . date('d/m/Y', strtotime($retiradaValida))
                                . '. Devolução até ' . date('d/m/Y', strtotime($dataDevolucao))
                                . '. Aguarde o aviso de que o material está pronto.';
                        }
                        registrarHistoricoPedido(
                            $pdo,
                            $id_pedido,
                            'em-separacao',
                            $mensagem,
                            $laboratoristaId,
                            $laboratoristaNome,
                            $laboratoristaPapel
                        );
                        $notify($pdo, $id_pedido, $uid, $mensagem, 'aprovado', $notCols, 'feliz');
                    }
                    break;

                case 'negar':
                    /* Negação → justificativa obrigatória */
                    if ($statusAtualPedido === 'renovacao-solicitada') {
                        if ($justificativa === '') {
                            $justificativa = 'Proposta de extensão não aprovada.';
                        }
                        $setStatus($pdo, $id_pedido, 'em-andamento', $statusCol, $updatedCol);

                        $stmtRen = $pdo->prepare('SELECT id_renovacao FROM Renovacao WHERE id_pedido = :id_pedido AND status = "pendente" ORDER BY id_renovacao DESC LIMIT 1');
                        $stmtRen->execute(['id_pedido' => $id_pedido]);
                        $idRen = (int) ($stmtRen->fetchColumn() ?: 0);
                        if ($idRen > 0) {
                            $pdo->prepare('UPDATE Renovacao SET status = "negada", motivo = :motivo WHERE id_renovacao = :id_renovacao')
                                ->execute(['motivo' => $justificativa, 'id_renovacao' => $idRen]);
                        }

                        registrarHistoricoPedido(
                            $pdo,
                            $id_pedido,
                            'em-andamento',
                            'Proposta de extensão negada. Justificativa: ' . $justificativa,
                            $laboratoristaId,
                            $laboratoristaNome,
                            $laboratoristaPapel
                        );

                        $uid = $getUserId($pdo, $id_pedido);
                        if ($uid) {
                            $notify(
                                $pdo,
                                $id_pedido,
                                $uid,
                                'Sua proposta de extensão foi negada. Justificativa: ' . $justificativa,
                                'negado',
                                $notCols,
                                'triste'
                            );
                        }
                    } else {
                        if (!in_array($statusAtualPedido, ['pendente', 'enviado'], true)) {
                            throw new RuntimeException('situacao_pedido');
                        }
                        if ($justificativa === '') {
                            throw new RuntimeException('justificativa');
                        }

                        $setStatus($pdo, $id_pedido, 'negado', $statusCol, $updatedCol, $motivoCol, $justificativa);

                        registrarHistoricoPedido(
                            $pdo,
                            $id_pedido,
                            'negado',
                            'Pedido negado. Justificativa: ' . $justificativa,
                            $laboratoristaId,
                            $laboratoristaNome,
                            $laboratoristaPapel
                        );

                        $uid = $getUserId($pdo, $id_pedido);
                        if ($uid) {
                            $notify($pdo, $id_pedido, $uid,
                                'Pedido negado. Justificativa: ' . $justificativa, 'negado', $notCols, 'triste');
                        }
                    }
                    break;

                case 'pronto-para-retirada':
                    if ($statusAtualPedido !== 'em-separacao') {
                        throw new RuntimeException('situacao_pedido');
                    }
                    if ($periodoEncerrado) {
                        throw new RuntimeException('periodo_encerrado');
                    }
                    $datas = $temPeriodo ? ['data_retirada_prevista' => $retiradaValida] : [];
                    $setStatus($pdo, $id_pedido, 'pronto-para-retirada', $statusCol, $updatedCol, null, null, $datas);
                    $mensagem = 'Seu pedido está pronto para retirada! Dirija-se ao laboratório para buscar.';
                    if ($temPeriodo) {
                        $mensagem = 'Seu pedido está pronto. Retire a partir de ' . date('d/m/Y', strtotime($retiradaValida))
                            . ' e devolva até ' . date('d/m/Y', strtotime($dataDevolucao)) . '.';
                    }
                    registrarHistoricoPedido(
                        $pdo,
                        $id_pedido,
                        'pronto-para-retirada',
                        $mensagem,
                        $laboratoristaId,
                        $laboratoristaNome,
                        $laboratoristaPapel
                    );
                    $notify($pdo, $id_pedido, $uid, $mensagem, 'pronto-para-retirada', $notCols, 'feliz');
                    break;

                case 'em-andamento':
                    if ($statusAtualPedido !== 'pronto-para-retirada' || !empty($pedidoAtual['data_retirada_real'])) {
                        throw new RuntimeException('situacao_pedido');
                    }
                    if ($periodoEncerrado) {
                        throw new RuntimeException('periodo_encerrado');
                    }
                    if ($temPeriodo && $hojeEmprestimo < $dataRetirada) {
                        throw new RuntimeException('retirada_antecipada');
                    }
                    $datas = array_key_exists('data_retirada_real', $pedidoAtual) ? ['data_retirada_real' => $hojeEmprestimo] : [];
                    if (array_key_exists('retirada_registrada_em', $pedidoAtual)) {
                        $datas['retirada_registrada_em'] = $agoraEmprestimo->format('Y-m-d H:i:s');
                    }
                    $setStatus($pdo, $id_pedido, 'em-andamento', $statusCol, $updatedCol, null, null, $datas);
                    registrarHistoricoPedido(
                        $pdo,
                        $id_pedido,
                        'em-andamento',
                        'Retirada dos materiais confirmada no laboratório. Empréstimo em andamento.',
                        $laboratoristaId,
                        $laboratoristaNome,
                        $laboratoristaPapel
                    );
                    break;

                case 'cancelar-expirado':
                    if (!$periodoEncerrado || !empty($pedidoAtual['data_retirada_real'])
                        || !in_array($statusAtualPedido, ['em-separacao', 'pronto-para-retirada'], true)) {
                        throw new RuntimeException('situacao_pedido');
                    }
                    $ajustarEstoque(false);
                    $setStatus($pdo, $id_pedido, 'cancelado', $statusCol, $updatedCol);
                    $msgCancelado = 'Pedido cancelado. O período terminou antes da retirada. Se ainda precisar dos materiais, envie um novo pedido com outras datas.';
                    registrarHistoricoPedido(
                        $pdo,
                        $id_pedido,
                        'cancelado',
                        $msgCancelado,
                        $laboratoristaId,
                        $laboratoristaNome,
                        $laboratoristaPapel
                    );
                    $notify($pdo, $id_pedido, $uid, $msgCancelado, 'cancelado', $notCols, 'triste');
                    break;

                case 'finalizar':
                    if (!in_array($statusAtualPedido, ['em-andamento', 'em-atraso', 'renovacao-solicitada'], true)) {
                        throw new RuntimeException('situacao_pedido');
                    }
                    if ($statusAtualPedido === 'renovacao-solicitada') {
                        try {
                            $pdo->prepare('UPDATE Renovacao SET status = "negada", motivo = "Pedido finalizado com a devolução do material." WHERE id_pedido = :id_pedido AND status = "pendente"')
                                ->execute(['id_pedido' => $id_pedido]);
                        } catch (Throwable) {}
                    }

                    $avaliacoesBrutas = json_decode((string) ($_POST['avaliacao_json'] ?? ''), true);
                    $avaliacoesPorItem = [];
                    $avaliacoesPorComp = [];
                    if (is_array($avaliacoesBrutas)) {
                        foreach ($avaliacoesBrutas as $av) {
                            if (!is_array($av)) {
                                continue;
                            }
                            $avItem = (int) ($av['id_item'] ?? 0);
                            $avComp = (int) ($av['id_comp'] ?? 0);
                            if ($avItem > 0) {
                                $avaliacoesPorItem[$avItem] = $av;
                            }
                            if ($avComp > 0 && !isset($avaliacoesPorComp[$avComp])) {
                                $avaliacoesPorComp[$avComp] = $av;
                            }
                        }
                    }

                    $itemCompCol = in_array('id_comp', $itemCols, true) ? 'id_comp'
                        : (in_array('id_componente', $itemCols, true) ? 'id_componente' : null);
                    $itemQtdCol = in_array('qtd_solicitada', $itemCols, true) ? 'qtd_solicitada'
                        : (in_array('quantidade', $itemCols, true) ? 'quantidade' : null);
                    $temIdItem = in_array('id_item', $itemCols, true);
                    $temQtdAprov = in_array('qtd_aprovada', $itemCols, true);
                    $temEstadoDev = in_array('estado_devolucao', $itemCols, true);
                    $temManutCol = in_array('qtd_manutencao', $compCols, true);
                    $temIndispCol = in_array('qtd_indisponivel', $compCols, true);
                    $temMovTable = !empty($getCols($pdo, 'Movimentacao_Estoque'));

                    if (!$itemTable || !$compQtdCol || !$itemCompCol || !$itemQtdCol || !in_array('id_pedido', $itemCols, true)) {
                        throw new RuntimeException('schema_estoque');
                    }

                    $selectItemSql = ($temIdItem ? 'id_item' : '0 AS id_item')
                        . ", {$itemCompCol} AS id_comp, "
                        . ($temQtdAprov ? "COALESCE(qtd_aprovada, {$itemQtdCol})" : $itemQtdCol) . ' AS qtd';
                    $stmtItensFin = $pdo->prepare("SELECT {$selectItemSql} FROM {$itemTable} WHERE id_pedido = :id ORDER BY {$itemCompCol}" . ($temIdItem ? ', id_item' : ''));
                    $stmtItensFin->execute(['id' => $id_pedido]);
                    $itensFin = $stmtItensFin->fetchAll();

                    $selCompCols = "id_comp, nome, {$compQtdCol} AS qtd_disp, nivel_minimo"
                        . ($temManutCol ? ', COALESCE(qtd_manutencao, 0) AS qtd_manut' : ', 0 AS qtd_manut')
                        . ($temIndispCol ? ', COALESCE(qtd_indisponivel, 0) AS qtd_indisp' : ', 0 AS qtd_indisp')
                        . ($compStatusCol !== null ? ", {$compStatusCol} AS status_comp" : ", 'disponivel' AS status_comp");
                    $stmtLockComp = $pdo->prepare("SELECT {$selCompCols} FROM Componente WHERE id_comp = :id FOR UPDATE");
                    $stmtMov = $temMovTable
                        ? $pdo->prepare('INSERT INTO Movimentacao_Estoque (id_comp, id_user, tipo, quantidade, data, motivo) VALUES (:id_comp, :id_user, :tipo, :qtd, :data, :motivo)')
                        : null;
                    $stmtUpdItemEstado = ($temIdItem && $temEstadoDev)
                        ? $pdo->prepare("UPDATE {$itemTable} SET estado_devolucao = :estado WHERE id_item = :id_item")
                        : null;

                    $ocorrencias = [];
                    $teveTriste = false;
                    $teveMeio = false;

                    foreach ($itensFin as $it) {
                        $idItemRow = (int) ($it['id_item'] ?? 0);
                        $idCompRow = (int) ($it['id_comp'] ?? 0);
                        $qtdRow = (int) ($it['qtd'] ?? 0);
                        if ($idCompRow <= 0 || $qtdRow <= 0) {
                            continue;
                        }

                        $stmtLockComp->execute(['id' => $idCompRow]);
                        $compRow = $stmtLockComp->fetch();
                        if (!$compRow) {
                            throw new RuntimeException('estoque_insuficiente');
                        }

                        $av = ($idItemRow > 0 && isset($avaliacoesPorItem[$idItemRow]))
                            ? $avaliacoesPorItem[$idItemRow]
                            : ($avaliacoesPorComp[$idCompRow] ?? null);

                        $nota = is_array($av) ? (string) ($av['nota'] ?? 'feliz') : 'feliz';
                        if (!in_array($nota, ['feliz', 'meio', 'triste'], true)) {
                            $nota = 'feliz';
                        }
                        $obsItem = is_array($av) ? trim((string) ($av['observacao'] ?? '')) : '';
                        $obsItem = mb_substr($obsItem, 0, 180, 'UTF-8');

                        $qtdOk = $qtdRow;
                        $qtdManutAdd = 0;
                        $qtdIndispAdd = 0;
                        $estadoDb = 'ok';

                        if ($nota === 'meio' || $nota === 'triste') {
                            $qtdProb = max(1, min($qtdRow, (int) ($av['qtd_problema'] ?? $qtdRow)));
                            $qtdOk = $qtdRow - $qtdProb;
                            $destino = $nota === 'meio'
                                ? 'manutencao'
                                : (((string) ($av['destino'] ?? 'indisponivel')) === 'manutencao' ? 'manutencao' : 'indisponivel');

                            if ($destino === 'manutencao') {
                                $qtdManutAdd = $qtdProb;
                                $estadoDb = $qtdOk > 0 ? 'parcial-manutencao' : 'manutencao';
                                if ($nota === 'meio') {
                                    $teveMeio = true;
                                } else {
                                    $teveTriste = true;
                                }
                                $ocorrencias[] = sprintf(
                                    '%s (%d/%d em manutenção%s)',
                                    (string) $compRow['nome'],
                                    $qtdManutAdd,
                                    $qtdRow,
                                    $obsItem !== '' ? ' — ' . $obsItem : ''
                                );
                            } else {
                                $qtdIndispAdd = $qtdProb;
                                $estadoDb = $qtdOk > 0 ? 'parcial-danificado' : 'danificado';
                                $teveTriste = true;
                                $ocorrencias[] = sprintf(
                                    '%s (%d/%d danificado/indisponível%s)',
                                    (string) $compRow['nome'],
                                    $qtdIndispAdd,
                                    $qtdRow,
                                    $obsItem !== '' ? ' — ' . $obsItem : ''
                                );
                            }
                        }

                        $novaDisp = (int) $compRow['qtd_disp'] + $qtdOk;
                        $novaManut = (int) $compRow['qtd_manut'] + $qtdManutAdd;
                        $novaIndisp = (int) $compRow['qtd_indisp'] + $qtdIndispAdd;

                        $updSets = ["{$compQtdCol} = :disp"];
                        $updParams = ['id' => $idCompRow, 'disp' => $novaDisp];
                        if ($temManutCol) {
                            $updSets[] = 'qtd_manutencao = :manut';
                            $updParams['manut'] = $novaManut;
                        }
                        if ($temIndispCol) {
                            $updSets[] = 'qtd_indisponivel = :indisp';
                            $updParams['indisp'] = $novaIndisp;
                        }
                        if ($compStatusCol !== null) {
                            $statusCompAtual = (string) ($compRow['status_comp'] ?? 'disponivel');
                            $novoStatusComp = in_array($statusCompAtual, ['manutencao', 'em-manutencao', 'em_manutencao'], true)
                                ? 'manutencao' : estoqueSituacao($novaDisp, (int) $compRow['nivel_minimo']);
                            $updSets[] = "{$compStatusCol} = :status_comp";
                            $updParams['status_comp'] = $novoStatusComp;
                        }

                        $pdo->prepare('UPDATE Componente SET ' . implode(', ', $updSets) . ' WHERE id_comp = :id')
                            ->execute($updParams);

                        if ($stmtUpdItemEstado !== null && $idItemRow > 0) {
                            $stmtUpdItemEstado->execute(['estado' => $estadoDb, 'id_item' => $idItemRow]);
                        }

                        if ($stmtMov !== null) {
                            if ($qtdOk > 0) {
                                $stmtMov->execute([
                                    'id_comp' => $idCompRow,
                                    'id_user' => $laboratoristaId,
                                    'tipo' => 'devolucao',
                                    'qtd' => $qtdOk,
                                    'data' => $hojeEmprestimo,
                                    'motivo' => "Devolução do pedido #{$id_pedido} (sem problemas)",
                                ]);
                            }
                            if ($qtdManutAdd > 0) {
                                $stmtMov->execute([
                                    'id_comp' => $idCompRow,
                                    'id_user' => $laboratoristaId,
                                    'tipo' => 'manutencao',
                                    'qtd' => $qtdManutAdd,
                                    'data' => $hojeEmprestimo,
                                    'motivo' => mb_substr("Devolução pedido #{$id_pedido}: " . ($obsItem !== '' ? $obsItem : 'Avaria / enviado para manutenção'), 0, 255, 'UTF-8'),
                                ]);
                            }
                            if ($qtdIndispAdd > 0) {
                                $stmtMov->execute([
                                    'id_comp' => $idCompRow,
                                    'id_user' => $laboratoristaId,
                                    'tipo' => 'baixa_dano',
                                    'qtd' => $qtdIndispAdd,
                                    'data' => $hojeEmprestimo,
                                    'motivo' => mb_substr("Devolução pedido #{$id_pedido}: " . ($obsItem !== '' ? $obsItem : 'Danificado / indisponível'), 0, 255, 'UTF-8'),
                                ]);
                            }
                        }
                    }

                    $datas = array_key_exists('data_devolucao_real', $pedidoAtual) ? ['data_devolucao_real' => $hojeEmprestimo] : [];
                    if (array_key_exists('devolucao_registrada_em', $pedidoAtual)) {
                        $datas['devolucao_registrada_em'] = $agoraEmprestimo->format('Y-m-d H:i:s');
                    }
                    $setStatus($pdo, $id_pedido, 'finalizado', $statusCol, $updatedCol, null, null, $datas);
                    atrasoResolverPorPedido($pdo, $id_pedido);

                    if (empty($ocorrencias)) {
                        $msgFinalizado = 'Devolução registrada sem problemas! Seu pedido foi finalizado.';
                        $humorFinal = 'feliz';
                    } else {
                        $msgFinalizado = 'Devolução registrada com ocorrências: ' . implode('; ', $ocorrencias) . '.';
                        $humorFinal = $teveTriste ? 'triste' : 'neutro';
                    }

                    registrarHistoricoPedido(
                        $pdo,
                        $id_pedido,
                        'finalizado',
                        $msgFinalizado,
                        $laboratoristaId,
                        $laboratoristaNome,
                        $laboratoristaPapel
                    );
                    $notify($pdo, $id_pedido, $uid, $msgFinalizado, 'finalizado', $notCols, $humorFinal);
                    break;
            }
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

        } catch (Throwable $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (in_array($e->getMessage(), ['estoque_insuficiente', 'schema_estoque'], true)) {
                $redirectUrl = './acessar.php?erro=estoque';
            } elseif (in_array($e->getMessage(), ['pedido_bloqueado', 'schema_responsavel', 'sessao_invalida', 'falha_liberar'], true)) {
                $redirectUrl = './acessar.php?erro=bloqueado';
            } elseif (in_array($e->getMessage(), ['situacao_pedido', 'periodo_encerrado', 'retirada_antecipada', 'justificativa'], true)) {
                $redirectUrl = './acessar.php?erro=' . $e->getMessage();
            } else {
                $redirectUrl = './acessar.php?erro=alteracao';
            }
        }
    }

    header('Location: ' . $redirectUrl);
    exit;
}

/* ══════════════════════════════════════════
   BUSCA PEDIDOS DO BD
══════════════════════════════════════════ */
$page_title = 'Pedidos';
require_once '../includes/header.php';

$pedidos = [];
$db_ok   = false;
$busca   = trim($_GET['q'] ?? '');
$filtro  = trim($_GET['status'] ?? '');
$pedidoAlvo = (int) (filter_var($_GET['pedido'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
$erro    = $_GET['erro'] ?? '';
$kpiTotal = 0;
$kpiAguardando = 0;
$kpiAndamento = 0;
$kpiAtrasados = 0;

try {
    $pdo = db();

    /* Garante colunas de posse do pedido (compatível com MariaDB e MySQL 8) */
    garantirColunasTabela($pdo, 'Pedido', [
        'id_laboratorista_responsavel' => 'INT NULL',
        'nome_laboratorista_responsavel' => 'VARCHAR(150) NULL',
        'fluxo_livre_laboratoristas' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS Renovacao (
        id_renovacao INT NOT NULL AUTO_INCREMENT,
        id_pedido INT NOT NULL,
        nova_data DATE NOT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'pendente',
        motivo TEXT NULL,
        PRIMARY KEY (id_renovacao)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    garantirColunasTabela($pdo, 'Renovacao', [
        'prazo_opcao' => 'VARCHAR(20) NULL',
        'justificativa' => 'TEXT NULL',
        'data_solicitada' => 'DATE NULL',
    ]);

    $getCols = static function (PDO $pdo, string $table): array {
        $stmt = $pdo->prepare('
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
        ');
        $stmt->execute(['table' => $table]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };

    $pedidoCols = $getCols($pdo, 'Pedido');
    $statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
        : (in_array('status', $pedidoCols, true) ? 'status' : null);
    $numeroCol = in_array('numero_pedido', $pedidoCols, true) ? 'numero_pedido' : null;
    $dataCriacaoCol = in_array('data_criacao', $pedidoCols, true) ? 'data_criacao' : null;
    $dataAtualizacaoCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;
    $devolucaoPrevistaCol = in_array('data_devolucao_prevista', $pedidoCols, true) ? 'data_devolucao_prevista' : null;
    $obsLaboratoristaCol = in_array('obs_laboratorista', $pedidoCols, true) ? 'obs_laboratorista' : null;
    $motivoNegacaoCol = in_array('motivo_negacao', $pedidoCols, true) ? 'motivo_negacao' : null;
    $responsavelIdCol = in_array('id_laboratorista_responsavel', $pedidoCols, true) ? 'id_laboratorista_responsavel' : null;
    $responsavelNomeCol = in_array('nome_laboratorista_responsavel', $pedidoCols, true) ? 'nome_laboratorista_responsavel' : null;
    $fluxoLivreCol = in_array('fluxo_livre_laboratoristas', $pedidoCols, true) ? 'fluxo_livre_laboratoristas' : null;
    $temArquivadoLab = in_array('arquivado_lab', $pedidoCols, true);

    $usuarioCols   = $getCols($pdo, 'Usuario');
    $fotoPerfilSql = in_array('foto_perfil', $usuarioCols, true) ? 'u.foto_perfil' : 'NULL';
    $matriculaSql  = in_array('matricula', $usuarioCols, true) ? 'u.matricula' : 'NULL';
    $turmaSql      = in_array('turma', $usuarioCols, true) ? 'u.turma' : 'NULL';
    $emailSql      = in_array('email', $usuarioCols, true) ? 'u.email' : 'NULL';
    $selectDatasPreview = [];
    foreach (['data_retirada_prevista', 'data_retirada_real', 'data_devolucao_real'] as $colunaData) {
        $selectDatasPreview[] = (in_array($colunaData, $pedidoCols, true) ? 'p.' . $colunaData : 'NULL') . ' AS ' . $colunaData;
    }
    $selectDatasPreview = implode(', ', $selectDatasPreview);

    if ($statusCol === null) {
        throw new RuntimeException('Coluna de status do pedido não encontrada.');
    }

    $condAtrasoSql1 = "p.{$statusCol} = 'em-atraso'";
    $condAtrasoSql2 = "p.{$statusCol} = 'em-atraso'";
    $paramsKpi = [];
    if ($devolucaoPrevistaCol !== null) {
        $condAtrasoSql1 = "(p.{$statusCol} = 'em-atraso' OR (p.{$statusCol} IN ('em-andamento', 'renovacao-solicitada') AND p.{$devolucaoPrevistaCol} IS NOT NULL AND DATE(p.{$devolucaoPrevistaCol}) < :hoje_kpi_1))";
        $condAtrasoSql2 = "(p.{$statusCol} = 'em-atraso' OR (p.{$statusCol} IN ('em-andamento', 'renovacao-solicitada') AND p.{$devolucaoPrevistaCol} IS NOT NULL AND DATE(p.{$devolucaoPrevistaCol}) < :hoje_kpi_2))";
        $paramsKpi = ['hoje_kpi_1' => $hojeEmprestimo, 'hoje_kpi_2' => $hojeEmprestimo];
    }
    $whereBaseKpi = $temArquivadoLab ? 'WHERE (p.arquivado_lab IS NULL OR p.arquivado_lab = 0)' : '';
    $stmtKpi = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN p.{$statusCol} IN ('pendente', 'enviado', 'renovacao-solicitada') THEN 1 ELSE 0 END) AS aguardando,
            SUM(CASE WHEN p.{$statusCol} IN ('em-separacao', 'pronto-para-retirada', 'em-andamento') AND NOT ({$condAtrasoSql1}) THEN 1 ELSE 0 END) AS andamento,
            SUM(CASE WHEN {$condAtrasoSql2} THEN 1 ELSE 0 END) AS atrasados
        FROM Pedido p
        {$whereBaseKpi}
    ");
    $stmtKpi->execute($paramsKpi);
    $kpiRow = $stmtKpi->fetch(PDO::FETCH_ASSOC) ?: [];
    $kpiTotal      = (int) ($kpiRow['total'] ?? 0);
    $kpiAguardando = (int) ($kpiRow['aguardando'] ?? 0);
    $kpiAndamento  = (int) ($kpiRow['andamento'] ?? 0);
    $kpiAtrasados  = (int) ($kpiRow['atrasados'] ?? 0);

    $where  = [];
    $params = [];

    if ($busca !== '') {
        $buscaConds = ['u.nome LIKE :busca_nome'];
        $params['busca_nome'] = '%' . $busca . '%';
        if (in_array('matricula', $usuarioCols, true)) {
            $buscaConds[] = 'u.matricula LIKE :busca_mat';
            $params['busca_mat'] = '%' . $busca . '%';
        }
        $buscaNum = ltrim($busca, '#');
        if ($buscaNum !== '' && ctype_digit($buscaNum)) {
            $buscaConds[] = 'p.id_pedido = :busca_id';
            $params['busca_id'] = (int) $buscaNum;
            if ($numeroCol !== null) {
                $buscaConds[] = 'p.' . $numeroCol . ' = :busca_num';
                $params['busca_num'] = (int) $buscaNum;
            }
        }
        $where[] = '(' . implode(' OR ', $buscaConds) . ')';
    }

    if ($filtro === 'aguardando') {
        $where[] = "p.{$statusCol} IN ('pendente', 'enviado', 'renovacao-solicitada')";
    } elseif ($filtro === 'andamento') {
        if ($devolucaoPrevistaCol !== null) {
            $where[] = "p.{$statusCol} IN ('em-separacao', 'pronto-para-retirada', 'em-andamento') AND NOT (p.{$statusCol} = 'em-andamento' AND p.{$devolucaoPrevistaCol} IS NOT NULL AND DATE(p.{$devolucaoPrevistaCol}) < :hoje_filtro)";
            $params['hoje_filtro'] = $hojeEmprestimo;
        } else {
            $where[] = "p.{$statusCol} IN ('em-separacao', 'pronto-para-retirada', 'em-andamento')";
        }
    } elseif ($filtro === 'atrasados' || $filtro === 'em-atraso') {
        if ($devolucaoPrevistaCol !== null) {
            $where[] = "(p.{$statusCol} = 'em-atraso' OR (p.{$statusCol} IN ('em-andamento', 'renovacao-solicitada') AND p.{$devolucaoPrevistaCol} IS NOT NULL AND DATE(p.{$devolucaoPrevistaCol}) < :hoje_filtro))";
            $params['hoje_filtro'] = $hojeEmprestimo;
        } else {
            $where[] = "p.{$statusCol} = 'em-atraso'";
        }
    } elseif ($filtro !== '') {
        $where[]          = 'p.' . $statusCol . ' = :status';
        $params['status'] = $filtro;
    }

    if ($pedidoAlvo > 0) {
        $where[] = 'p.id_pedido = :pedido_alvo';
        $params['pedido_alvo'] = $pedidoAlvo;
    } elseif ($temArquivadoLab) {
        $where[] = '(p.arquivado_lab IS NULL OR p.arquivado_lab = 0)';
    }

    $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $selectNumero = ($numeroCol !== null ? 'p.' . $numeroCol : 'p.id_pedido') . ' AS numero_pedido';
    $selectStatus = 'p.' . $statusCol . ' AS status_pedido';
    if ($dataAtualizacaoCol !== null && $dataCriacaoCol !== null) {
        $selectData = "DATE_FORMAT(COALESCE(p.{$dataAtualizacaoCol}, p.{$dataCriacaoCol}), '%d/%m/%Y') AS data_fmt";
    } elseif ($dataAtualizacaoCol !== null) {
        $selectData = "DATE_FORMAT(p.{$dataAtualizacaoCol}, '%d/%m/%Y') AS data_fmt";
    } elseif ($dataCriacaoCol !== null) {
        $selectData = "DATE_FORMAT(p.{$dataCriacaoCol}, '%d/%m/%Y') AS data_fmt";
    } else {
        $selectData = 'NULL AS data_fmt';
    }
    $selectDataCriacaoRaw = $dataCriacaoCol !== null ? 'p.' . $dataCriacaoCol . ' AS data_criacao_raw' : 'NULL AS data_criacao_raw';

    if ($dataAtualizacaoCol !== null && $dataCriacaoCol !== null) {
        $orderBy = "COALESCE(p.{$dataAtualizacaoCol}, p.{$dataCriacaoCol}) DESC, p.id_pedido DESC";
    } elseif ($dataAtualizacaoCol !== null) {
        $orderBy = "p.{$dataAtualizacaoCol} DESC, p.id_pedido DESC";
    } elseif ($dataCriacaoCol !== null) {
        $orderBy = "p.{$dataCriacaoCol} DESC, p.id_pedido DESC";
    } else {
        $orderBy = 'p.id_pedido DESC';
    }

    $joinResponsavel = $responsavelIdCol !== null ? 'LEFT JOIN Usuario ulab ON ulab.id_user = p.' . $responsavelIdCol : '';
    $selectResponsavelId = $responsavelIdCol !== null ? 'p.' . $responsavelIdCol . ' AS id_laboratorista_responsavel' : 'NULL AS id_laboratorista_responsavel';
    if ($responsavelIdCol !== null && $responsavelNomeCol !== null) {
        $selectResponsavelNome = "COALESCE(NULLIF(ulab.nome, ''), NULLIF(p.{$responsavelNomeCol}, '')) AS nome_laboratorista_responsavel";
    } elseif ($responsavelIdCol !== null) {
        $selectResponsavelNome = 'ulab.nome AS nome_laboratorista_responsavel';
    } else {
        $selectResponsavelNome = 'NULL AS nome_laboratorista_responsavel';
    }
    $selectObsAluno = $obsLaboratoristaCol !== null ? 'p.' . $obsLaboratoristaCol . ' AS mensagem_aluno' : 'NULL AS mensagem_aluno';
    $selectMotivoNegacao = $motivoNegacaoCol !== null ? 'p.' . $motivoNegacaoCol . ' AS motivo_negacao' : 'NULL AS motivo_negacao';
    $selectFluxoLivre = $fluxoLivreCol !== null ? 'p.' . $fluxoLivreCol . ' AS fluxo_livre_laboratoristas' : '0 AS fluxo_livre_laboratoristas';
    $selectDataDevolucaoPrevista = $devolucaoPrevistaCol !== null ? 'p.' . $devolucaoPrevistaCol . ' AS data_devolucao_prevista' : 'NULL AS data_devolucao_prevista';

    $stmt = $pdo->prepare("
        SELECT
            p.id_pedido,
            p.id_user AS id_estudante,
            p.id_user,
            {$selectNumero},
            {$selectStatus},
            {$selectData},
            {$selectDataCriacaoRaw},
            u.nome AS nome_estudante,
            {$fotoPerfilSql} AS foto_perfil_estudante,
            {$matriculaSql} AS matricula_estudante,
            {$turmaSql} AS turma_estudante,
            {$emailSql} AS email_estudante,
            {$selectDatasPreview},
            {$selectResponsavelId},
            {$selectResponsavelNome},
            {$selectObsAluno},
            {$selectMotivoNegacao},
            {$selectFluxoLivre},
            {$selectDataDevolucaoPrevista}
        FROM Pedido p
        JOIN Usuario u ON u.id_user = p.id_user
        {$joinResponsavel}
        {$w}
        ORDER BY {$orderBy}
    ");
    $stmt->execute($params);
    $pedidos = $stmt->fetchAll();
    $db_ok   = true;

    /* ── Itens por pedido (para o pop-up de preview) ─ */
    $itens_por_pedido = [];
    $renovacao_por_pedido = [];
    $avaliacao_por_pedido = [];
    if (!empty($pedidos)) {
        $ids          = array_column($pedidos, 'id_pedido');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $itemPedidoColsLista = $getCols($pdo, 'Item_Pedido');
            $qtdAprovadaSql = in_array('qtd_aprovada', $itemPedidoColsLista, true) ? 'ip.qtd_aprovada' : 'NULL';
            $idItemSql = in_array('id_item', $itemPedidoColsLista, true) ? 'ip.id_item' : '0';
            $estadoDevSql = in_array('estado_devolucao', $itemPedidoColsLista, true) ? 'ip.estado_devolucao' : 'NULL';
            $stmtItens = $pdo->prepare("
                SELECT {$idItemSql} AS id_item, ip.id_pedido, ip.qtd_solicitada, {$qtdAprovadaSql} AS qtd_aprovada,
                       {$estadoDevSql} AS estado_devolucao, c.id_comp, c.nome AS nome_comp, c.imagem_url
                FROM Item_Pedido ip
                JOIN Componente c ON c.id_comp = ip.id_comp
                WHERE ip.id_pedido IN ({$placeholders})
            ");
            $stmtItens->execute($ids);
            foreach ($stmtItens->fetchAll() as $row) {
                $row['imagem_url'] = resolverUrlImagem($row['imagem_url'] ?? '');
                $itens_por_pedido[(int) $row['id_pedido']][] = $row;
            }
        } catch (Throwable) { /* ignora se tabelas não existem */ }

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
            foreach ($stmtHistFin->fetchAll() as $hf) {
                $avaliacao_por_pedido[(int) $hf['id_pedido']] = [
                    'descricao' => (string) ($hf['descricao'] ?? ''),
                    'nome_ator' => (string) ($hf['nome_ator'] ?? ''),
                    'criado_em' => (string) ($hf['criado_em'] ?? ''),
                ];
            }
        } catch (Throwable) { /* ignora se tabela não existe */ }

        try {
            $stmtRen = $pdo->prepare("SELECT r.id_pedido, r.prazo_opcao, r.data_solicitada, r.justificativa
                FROM Renovacao r
                INNER JOIN (
                    SELECT id_pedido, MAX(id_renovacao) AS max_id
                    FROM Renovacao
                    WHERE status = 'pendente' AND id_pedido IN ({$placeholders})
                    GROUP BY id_pedido
                ) m ON m.max_id = r.id_renovacao");
            $stmtRen->execute($ids);
            foreach ($stmtRen->fetchAll() as $rr) {
                $renovacao_por_pedido[(int) ($rr['id_pedido'] ?? 0)] = $rr;
            }
        } catch (Throwable) { /* ignora se tabela não existe */ }
    }

} catch (Throwable) {
    /* BD indisponível */
}

/* ── Mapa de status → label + classe CSS ─ */
$status_map = [
    'pendente'             => ['label' => 'Pendente',             'class' => 'pendente'],
    'em-separacao'         => ['label' => 'Em separação',         'class' => 'em-separacao'],
    'pronto-para-retirada' => ['label' => 'Pronto para retirada', 'class' => 'pronto-para-retirada'],
    'em-andamento'         => ['label' => 'Aguardando devolução', 'class' => 'em-andamento'],
    'em-atraso'            => ['label' => 'Em atraso',            'class' => 'negado'],
    'negado'               => ['label' => 'Negado',               'class' => 'negado'],
    'cancelado'            => ['label' => 'Cancelado',            'class' => 'cancelado'],
    'finalizado'           => ['label' => 'Devolvido',            'class' => 'finalizado'],
    'renovacao-solicitada' => ['label' => 'Renovação solicitada', 'class' => 'renovacao-solicitada'],
];
?>

<link rel="stylesheet" href="../assets/css/pedido-calendario-preview.css?v=2">
<link rel="stylesheet" href="../assets/css/pedidos-agrupados.css?v=2">
<style>
    /* ══════════════════════════════════════════
       CONTEÚDO PRINCIPAL
    ══════════════════════════════════════════ */
    .main {
        padding: 48px 48px 80px;
        max-width: 1300px;
        margin: 0 auto;
    }

    /* ── Cabeçalho da página ──────────────── */
    .page-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 24px;
    }

    .page-title-wrap {
        min-width: 0;
    }

    .page-title {
        font-size: 2.75rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.08;
        letter-spacing: -0.02em;
    }

    .page-subtitle {
        margin-top: 6px;
        font-size: 0.92rem;
        color: var(--texto-secundario);
        line-height: 1.45;
    }

    .header-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
    }

    .btn-back {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        transition: background-color 0.15s, border-color 0.15s;
        flex-shrink: 0;
    }

    .btn-back:hover { background-color: var(--bg-controle-hover); border-color: var(--borda-foco); }
    .btn-back svg { width: 20px; height: 20px; }

    .btn-arquivados-nav {
        height: 44px;
        padding: 0 16px;
        border-radius: 12px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        font-size: 0.84rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none;
        white-space: nowrap;
        transition: background-color 0.15s, border-color 0.15s;
    }

    .btn-arquivados-nav:hover { background-color: var(--bg-controle-hover); border-color: var(--borda-foco); }
    .btn-arquivados-nav svg { width: 16px; height: 16px; flex-shrink: 0; }

    /* ── KPIs resumidos (clicáveis como filtro rápido) ── */
    .kpi-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 14px;
        margin-bottom: 24px;
    }

    .kpi-card {
        display: flex;
        flex-direction: column;
        gap: 6px;
        padding: 18px 20px;
        border-radius: 16px;
        background-color: var(--bg-superficie);
        border: 1.5px solid var(--borda-card);
        text-decoration: none;
        color: inherit;
        transition: border-color 0.18s, background-color 0.18s, transform 0.18s;
    }

    .kpi-card:hover {
        border-color: var(--borda-foco);
        background-color: var(--bg-hover-linha);
    }

    .kpi-card.ativo {
        border-color: var(--borda-destaque);
        background-color: var(--bg-modal);
    }

    .kpi-card.alerta-atraso {
        border-color: var(--borda-erro);
    }

    .kpi-card.alerta-atraso.ativo {
        background-color: var(--bg-erro-sutil);
        border-color: var(--cor-erro);
    }

    .kpi-label {
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: var(--texto-suave);
    }

    .kpi-val {
        font-size: 1.95rem;
        font-weight: 800;
        line-height: 1.05;
        color: var(--texto-principal);
        font-variant-numeric: tabular-nums;
    }

    .kpi-val.blue { color: var(--cor-primaria); }
    .kpi-val.green { color: var(--cor-sucesso); }
    .kpi-val.red { color: var(--cor-erro); }

    /* ── Barra de busca + filtro unificada ── */
    .toolbar {
        display: flex;
        gap: 12px;
        align-items: center;
        flex-wrap: wrap;
        margin-bottom: 28px;
    }

    .search-wrap {
        flex: 1 1 300px;
        position: relative;
        max-width: 560px;
    }

    .search-wrap input {
        width: 100%;
        padding: 12px 46px 12px 18px;
        background-color: var(--bg-superficie);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 12px;
        color: var(--texto-principal);
        font-size: 0.9rem;
        outline: none;
        transition: border-color 0.2s, background-color 0.2s;
    }

    .search-wrap input::placeholder { color: var(--texto-auxiliar); }
    .search-wrap input:focus        { border-color: var(--borda-foco); background-color: var(--bg-modal); }

    .search-wrap button {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        background: none;
        border: none;
        color: var(--texto-suave);
        cursor: pointer;
        display: flex;
        align-items: center;
        padding: 4px;
    }

    .search-wrap button:hover { color: var(--texto-principal); }

    .toolbar-select {
        height: 44px;
        padding: 0 38px 0 14px;
        background-color: var(--bg-superficie);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 12px;
        color: var(--texto-principal);
        font-size: 0.86rem;
        font-weight: 600;
        font-family: inherit;
        cursor: pointer;
        outline: none;
        -webkit-appearance: none;
        appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%23888888' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
        background-repeat: no-repeat;
        background-position: right 13px center;
        transition: border-color 0.15s;
    }

    .toolbar-select:hover,
    .toolbar-select:focus {
        border-color: var(--borda-foco);
    }

    .btn-limpar-inline {
        height: 44px;
        padding: 0 16px;
        border-radius: 12px;
        background: none;
        border: 1px solid var(--borda-forte);
        color: var(--texto-suave);
        font-size: 0.84rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        text-decoration: none;
        white-space: nowrap;
        transition: border-color 0.15s, color 0.15s, background-color 0.15s;
    }

    .btn-limpar-inline:hover {
        border-color: var(--borda-foco);
        color: var(--texto-principal);
        background-color: var(--bg-controle);
    }

    /* ── Alerta de erro ───────────────────── */
    .alert-erro {
        background-color: var(--bg-erro-sutil);
        border: 1px solid var(--borda-erro);
        border-radius: 12px;
        padding: 14px 20px;
        color: var(--texto-erro);
        font-size: 0.9rem;
        margin-bottom: 24px;
    }

    /* ── Subtítulo seção ──────────────────── */
    .section-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 18px;
    }

    .section-title {
        font-size: 1.3rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin: 0;
    }

    .section-count {
        font-size: 0.8rem;
        font-weight: 600;
        color: var(--texto-suave);
        padding: 4px 11px;
        border-radius: 999px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
    }

    /* ── Cards de pedido ──────────────────── */
    .pedidos-list {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }

    .pedido-card {
        position: relative;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 16px;
        padding: 20px 24px;
        display: flex;
        align-items: center;
        gap: 20px;
        cursor: pointer;
        transition: border-color 0.16s, background-color 0.16s;
    }

    .pedido-card:hover {
        border-color: var(--borda-foco);
        background-color: var(--bg-hover-linha);
    }

    .pedido-card:focus-visible {
        outline: 2px solid var(--borda-destaque);
        outline-offset: 2px;
    }

    .pedido-card.atrasado {
        border-color: var(--borda-erro);
        border-left: 4px solid var(--cor-erro);
    }

    .pedido-card.atrasado:hover {
        border-color: var(--cor-erro);
    }

    .pedido-info {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .pedido-top-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px 10px;
    }

    .pedido-numero {
        font-size: 1.08rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin: 0;
        letter-spacing: -0.01em;
    }

    .pedido-card.atrasado .pedido-numero {
        color: var(--cor-erro-claro);
    }

    .pedido-chip {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 0.74rem;
        font-weight: 600;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-padrao);
        color: var(--texto-secundario);
        white-space: nowrap;
    }

    .pedido-chip.renovacao {
        background-color: var(--bg-alerta-sutil);
        border-color: var(--borda-alerta);
        color: var(--texto-alerta);
    }

    .pedido-requester-row {
        display: flex;
        align-items: center;
        gap: 9px;
        min-width: 0;
    }

    .pedido-mini-avatar {
        width: 26px;
        height: 26px;
        border-radius: 50%;
        object-fit: cover;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-controle);
        flex-shrink: 0;
    }

    .pedido-mini-avatar-ph {
        width: 26px;
        height: 26px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-auxiliar);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .pedido-estudante-nome {
        font-size: 0.9rem;
        font-weight: 700;
        color: var(--texto-principal);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .pedido-meta-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px 16px;
        font-size: 0.8rem;
        color: var(--texto-secundario);
    }

    .pedido-meta-item {
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .pedido-meta-item svg {
        width: 13px;
        height: 13px;
        color: var(--texto-auxiliar);
        flex-shrink: 0;
    }

    .pedido-aviso-linha {
        font-size: 0.78rem;
        font-weight: 600;
        line-height: 1.4;
    }

    .pedido-aviso-linha.alerta { color: var(--cor-alerta); }
    .pedido-aviso-linha.erro   { color: var(--texto-erro); }

    /* ── Botão "Em atraso" (clicável para abrir e-mail automático) ── */
    .btn-em-atraso {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        height: 38px;
        padding: 0 15px;
        border-radius: 10px;
        border: 1.5px solid var(--borda-erro);
        background-color: var(--bg-erro-card);
        color: var(--texto-erro);
        font-size: 0.82rem;
        font-weight: 700;
        font-family: inherit;
        cursor: pointer;
        white-space: nowrap;
        transition: background-color 0.16s, border-color 0.16s, transform 0.16s, box-shadow 0.16s;
    }

    .btn-em-atraso:hover {
        background-color: var(--cor-erro-forte);
        border-color: var(--cor-erro-forte);
        color: #ffffff;
        transform: translateY(-1px);
        box-shadow: 0 6px 16px rgba(220, 38, 38, 0.28);
    }

    .btn-em-atraso:hover .atraso-dot {
        background-color: #ffffff;
        box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.25);
    }

    .btn-em-atraso:hover .atraso-dias-tag {
        background-color: rgba(255, 255, 255, 0.2);
        color: #ffffff;
    }

    .btn-em-atraso svg {
        width: 15px;
        height: 15px;
        flex-shrink: 0;
    }

    .atraso-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background-color: var(--cor-erro);
        box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.22);
        flex-shrink: 0;
    }

    .atraso-dias-tag {
        font-size: 0.72rem;
        font-weight: 800;
        padding: 2px 7px;
        border-radius: 999px;
        background-color: rgba(239, 68, 68, 0.16);
        color: inherit;
        font-variant-numeric: tabular-nums;
    }

    .preview-atraso-alert {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        padding: 12px 14px;
        border-radius: 12px;
        border: 1px solid var(--borda-erro);
        background-color: var(--bg-erro-card);
        color: var(--texto-erro);
        font-size: 0.83rem;
        font-weight: 600;
        margin-bottom: 14px;
    }

    .preview-atraso-alert-text {
        display: flex;
        align-items: center;
        gap: 9px;
        flex: 1;
        min-width: 200px;
        line-height: 1.45;
    }

    .preview-atraso-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        border: 1px solid var(--borda-erro);
        background-color: var(--cor-erro-forte);
        color: #ffffff;
        border-radius: 9px;
        padding: 7px 13px;
        font-size: 0.78rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        white-space: nowrap;
        transition: background-color 0.15s, transform 0.15s;
    }

    .preview-atraso-btn:hover {
        background-color: var(--cor-erro-hover);
        transform: translateY(-1px);
    }

    .preview-atraso-btn svg {
        width: 14px;
        height: 14px;
    }

    /* ── Ações do card ────────────────────── */
    .pedido-actions {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-shrink: 0;
    }

    .atendimento-wrap {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }

    .atendimento-pergunta {
        font-size: 0.82rem;
        color: var(--texto-secundario);
        font-weight: 600;
    }

    .btn-atendimento {
        border: none;
        border-radius: 10px;
        height: 38px;
        padding: 0 14px;
        color: #ffffff;
        font-size: 0.82rem;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        gap: 7px;
        cursor: pointer;
        font-family: inherit;
        text-decoration: none;
        white-space: nowrap;
        transition: filter 0.15s, transform 0.15s;
    }

    .btn-atendimento:hover { filter: brightness(1.08); }
    .btn-atendimento svg { width: 15px; height: 15px; }

    .btn-atendimento.verde { background-color: var(--cor-sucesso-forte); }

    .pedido-bloqueado {
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-secundario);
        border-radius: 10px;
        height: 38px;
        padding: 0 14px;
        display: inline-flex;
        align-items: center;
        font-size: 0.82rem;
        font-weight: 700;
        white-space: nowrap;
    }

    /* ── Status badges ────────────────────── */
    .status-badge {
        padding: 9px 18px;
        border-radius: 8px;
        font-size: 0.8rem;
        font-weight: 700;
        white-space: nowrap;
        text-align: center;
        min-width: 110px;
    }

    .status-badge.pendente,
    .status-badge.enviado              { background-color: var(--status-enviado-bg); color: var(--status-enviado-texto); }
    .status-badge.em-separacao         { background-color: var(--status-separacao-bg); color: var(--status-separacao-texto); }
    .status-badge.pronto-para-retirada,
    .status-badge.renovacao-solicitada { background-color: var(--status-pronto-bg); color: var(--status-pronto-texto); }
    .status-badge.em-andamento         { background-color: var(--status-andamento-bg); color: var(--status-andamento-texto); }
    .status-badge.negado,
    .status-badge.cancelado,
    .status-badge.em-atraso            { background-color: var(--status-cancelado-bg); color: var(--status-cancelado-texto); }
    .status-badge.finalizado           { background-color: var(--status-finalizado-bg); color: var(--status-finalizado-texto); }
    .status-badge.em-atendimento-lab   { background-color: var(--status-atendimento-bg); color: var(--status-atendimento-texto); }

    /* ── Botão de menu (3 risquinhos) ──────── */
    .btn-menu {
        width: 42px;
        height: 42px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        position: relative;
        transition: background-color 0.15s;
    }

    .btn-menu:hover { background-color: var(--bg-controle-hover); }
    .btn-menu svg   { width: 18px; height: 18px; pointer-events: none; }

    /* ── Dropdown de ações ────────────────── */
    .menu-wrap {
        position: relative;
    }

    .menu-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 8px);
        right: 0;
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 12px;
        min-width: 220px;
        overflow: hidden;
        box-shadow: var(--sombra-modal);
        z-index: 95;
    }

    .menu-dropdown.open-up {
        top: auto;
        bottom: calc(100% + 8px);
    }

    .menu-dropdown.open { display: block; }

    .menu-item {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 13px 18px;
        background: none;
        border: none;
        border-bottom: 1px solid var(--borda-card);
        color: var(--texto-principal);
        font-size: 0.88rem;
        cursor: pointer;
        text-align: left;
        transition: background-color 0.15s;
        font-family: inherit;
    }

    .menu-item:last-child { border-bottom: none; }
    .menu-item:hover      { background-color: var(--bg-controle); }

    .menu-item svg { width: 16px; height: 16px; flex-shrink: 0; }

    .menu-item.danger       { color: var(--cor-erro-claro); }
    .menu-item.danger:hover { background-color: var(--bg-erro-hover); }

    .menu-item.success       { color: var(--cor-sucesso); }
    .menu-item.success:hover { background-color: var(--bg-sucesso-sutil); }

    /* ── Estado vazio / erro BD ───────────── */
    .empty-state {
        text-align: center;
        padding: 60px 0;
        color: var(--texto-placeholder);
        font-size: 1rem;
    }

    .db-error {
        background-color: var(--bg-erro-sutil);
        border: 1px solid var(--borda-erro);
        border-radius: 16px;
        padding: 40px;
        text-align: center;
        color: var(--texto-suave);
    }

    .db-error h2 { color: var(--cor-erro); margin-bottom: 8px; }

    /* ══════════════════════════════════════════
       MODAL (negação com justificativa)
    ══════════════════════════════════════════ */
    .modal-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 200;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    .modal-overlay.open { display: flex; }

    .modal-box {
        background-color: var(--bg-modal);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        padding: 36px 40px;
        width: 100%;
        max-width: 480px;
    }

    .modal-title {
        font-size: 1.4rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin-bottom: 8px;
    }

    .modal-desc {
        font-size: 0.88rem;
        color: var(--texto-suave);
        margin-bottom: 24px;
        line-height: 1.6;
    }

    .modal-desc strong { color: var(--texto-principal); }

    .modal-label {
        display: block;
        font-size: 0.85rem;
        font-weight: 600;
        color: var(--texto-medio);
        margin-bottom: 8px;
    }

    .modal-textarea {
        width: 100%;
        min-height: 110px;
        padding: 12px 16px;
        background-color: var(--bg-subpainel);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 10px;
        color: var(--texto-principal);
        font-size: 0.9rem;
        font-family: inherit;
        resize: none;
        outline: none;
        transition: border-color 0.2s;
        margin-bottom: 6px;
    }

    .modal-textarea:focus { border-color: var(--borda-foco); }

    .modal-hint {
        font-size: 0.78rem;
        color: var(--texto-auxiliar);
        margin: 0;
    }

    .modal-textarea-meta {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 24px;
    }

    .modal-textarea-contador {
        font-size: 0.75rem;
        color: var(--texto-auxiliar);
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }

    .modal-hint.error { color: var(--cor-erro-claro); }

    .modal-actions {
        display: flex;
        gap: 12px;
        justify-content: flex-end;
    }

    .btn-cancelar-modal {
        padding: 11px 24px;
        background: none;
        border: 1px solid var(--borda-forte);
        border-radius: 10px;
        color: var(--texto-suave);
        font-size: 0.88rem;
        cursor: pointer;
        font-family: inherit;
        transition: border-color 0.15s, color 0.15s;
    }

    .btn-cancelar-modal:hover { border-color: var(--borda-foco); color: var(--texto-principal); }

    .btn-confirmar-negar {
        padding: 11px 24px;
        background-color: var(--cor-erro-forte);
        border: none;
        border-radius: 10px;
        color: #ffffff;
        font-size: 0.88rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        transition: background-color 0.15s;
    }

    .btn-confirmar-negar:hover { background-color: var(--cor-erro-hover); }

    .btn-extensao {
        width: 42px;
        height: 42px;
        border-radius: 10px;
        background-color: var(--bg-alerta-sutil);
        border: 1px solid var(--borda-alerta);
        color: var(--cor-alerta);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        transition: background-color 0.15s;
    }
    .btn-extensao:hover { background-color: var(--bg-alerta-badge); }
    .btn-extensao svg { width: 18px; height: 18px; pointer-events: none; }

    /* ── Modal preview do pedido ─────────── */
    .preview-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 300;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }
    .preview-overlay.open { display: flex; }

    .preview-box {
        background-color: var(--bg-superficie-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 22px;
        width: 100%;
        max-width: 420px;
        overflow: hidden;
    }

    .preview-header {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 10px;
        padding: 28px 28px 20px;
        border-bottom: 1px solid var(--borda-card);
        background-color: var(--bg-subpainel);
    }

    .preview-avatar {
        width: 72px;
        height: 72px;
        border-radius: 50%;
        object-fit: cover;
        border: 2px solid var(--borda-controle);
        background-color: var(--bg-controle);
    }

    .preview-avatar-placeholder {
        width: 72px;
        height: 72px;
        border-radius: 50%;
        background-color: var(--bg-controle);
        border: 2px solid var(--borda-controle);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--texto-auxiliar);
        flex-shrink: 0;
    }

    .preview-nome {
        font-size: 1rem;
        font-weight: 700;
        color: var(--texto-principal);
    }

    .preview-body {
        padding: 20px 28px 4px;
        max-height: 360px;
        overflow-y: auto;
    }

    .preview-subtitle {
        font-size: 0.75rem;
        font-weight: 600;
        color: var(--texto-auxiliar);
        text-transform: uppercase;
        letter-spacing: 0.06em;
        margin-bottom: 14px;
    }

    .preview-items-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
        padding-bottom: 20px;
    }

    .preview-item {
        display: flex;
        align-items: center;
        gap: 14px;
        background-color: var(--bg-cabecalho-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 12px;
        padding: 12px 16px;
    }

    .preview-item-img {
        width: 52px;
        height: 52px;
        border-radius: 8px;
        object-fit: cover;
        background-color: var(--bg-controle);
        flex-shrink: 0;
    }

    .preview-item-placeholder {
        width: 52px;
        height: 52px;
        border-radius: 8px;
        background-color: var(--bg-controle);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--texto-placeholder);
        flex-shrink: 0;
    }

    .preview-item-info  { flex: 1; min-width: 0; }

    .preview-item-nome {
        font-size: 0.9rem;
        font-weight: 600;
        color: var(--texto-principal);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .preview-item-qtd {
        font-size: 0.8rem;
        color: var(--texto-secundario);
        margin-top: 3px;
    }

    .preview-empty {
        text-align: center;
        color: var(--texto-placeholder);
        font-size: 0.9rem;
        padding: 20px 0;
    }

    .preview-msg-wrap {
        border-top: 1px solid var(--borda-card);
        margin-top: 6px;
        padding-top: 14px;
        padding-bottom: 16px;
    }

    .preview-msg-title {
        font-size: 0.75rem;
        font-weight: 600;
        color: var(--texto-auxiliar);
        text-transform: uppercase;
        letter-spacing: 0.06em;
        margin-bottom: 8px;
    }

    .preview-msg-box {
        background-color: var(--bg-cabecalho-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 10px;
        padding: 10px 12px;
        color: var(--texto-medio);
        font-size: 0.84rem;
        line-height: 1.5;
        white-space: pre-wrap;
        word-break: break-word;
    }

    .preview-msg-empty {
        color: var(--texto-auxiliar);
        font-size: 0.82rem;
    }

    .preview-date-highlight {
        margin-top: 10px;
        border: 1px solid var(--borda-info);
        background-color: var(--bg-info-badge);
        color: var(--texto-info);
        border-radius: 10px;
        padding: 10px 12px;
        font-size: 0.9rem;
        font-weight: 700;
        line-height: 1.35;
        display: none;
    }

    .preview-close {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 10px;
        padding: 0 28px 22px;
    }

    .btn-fechar-preview {
        padding: 9px 22px;
        background: none;
        border: 1px solid var(--borda-padrao);
        border-radius: 10px;
        color: var(--texto-suave);
        font-size: 0.85rem;
        cursor: pointer;
        font-family: inherit;
        transition: border-color 0.15s, color 0.15s;
    }
    .btn-fechar-preview:hover { border-color: var(--borda-foco); color: var(--texto-principal); }

    /* Detalhes do pedido: cabeçalho + 3 chaves animadas + corpo rolável. */
    body.preview-pedido-aberto { overflow: hidden; }
    #modalPreview .preview-box {
        max-width: 640px;
        max-height: calc(100vh - 36px);
        max-height: calc(100dvh - 36px);
        display: flex;
        flex-direction: column;
    }
    #modalPreview .preview-header {
        align-items: stretch;
        gap: 14px;
        padding: 20px 24px 16px;
        flex-shrink: 0;
    }
    .preview-title-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }
    .preview-head-right {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .preview-x-btn {
        width: 34px;
        height: 34px;
        border-radius: 10px;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-controle);
        color: var(--texto-suave);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        transition: background-color 0.15s, color 0.15s, border-color 0.15s;
    }
    .preview-x-btn:hover {
        background-color: var(--bg-controle-hover);
        border-color: var(--borda-foco);
        color: var(--texto-principal);
    }
    .preview-x-btn svg { width: 16px; height: 16px; }
    .preview-eyebrow {
        font-size: 0.74rem;
        color: var(--texto-suave);
        margin-bottom: 3px;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        font-weight: 600;
    }
    .preview-title { font-size: 1.28rem; font-weight: 800; color: var(--texto-principal); margin: 0; }
    .preview-requester { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .preview-requester-info { min-width: 0; }
    #modalPreview .preview-avatar,
    #modalPreview .preview-avatar-placeholder { width: 42px; height: 42px; flex-shrink: 0; }
    #modalPreview .preview-nome { margin: 0; font-size: 0.94rem; overflow-wrap: anywhere; }
    .preview-cadastro { color: var(--texto-suave); font-size: 0.78rem; margin-top: 2px; overflow-wrap: anywhere; }

    /* ── Chaves animadas (Geral | Descrição | Agenda) ── */
    .preview-tabs {
        position: relative;
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 4px;
        padding: 4px;
        border-radius: 12px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
    }
    .preview-tab-thumb {
        position: absolute;
        top: 4px;
        left: 0;
        height: calc(100% - 8px);
        border-radius: 9px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.14);
        pointer-events: none;
        opacity: 0;
        transition: transform 280ms var(--anim-ease, cubic-bezier(0.22, 1, 0.36, 1)),
                    width 280ms var(--anim-ease, cubic-bezier(0.22, 1, 0.36, 1)),
                    opacity 160ms ease;
        will-change: transform, width;
    }
    .preview-tab-thumb.is-visible { opacity: 1; }
    .preview-tab-thumb.is-instant { transition: none; }
    .preview-tab {
        position: relative;
        z-index: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        height: 36px;
        padding: 0 10px;
        border: none;
        border-radius: 9px;
        background: transparent;
        color: var(--texto-secundario);
        font-family: inherit;
        font-size: 0.83rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        transition: color 180ms ease;
    }
    .preview-tab:hover { color: var(--texto-principal); }
    .preview-tab[aria-selected="true"] { color: var(--texto-principal); }
    .preview-tab svg { width: 15px; height: 15px; flex-shrink: 0; opacity: 0.82; }
    .preview-tab[aria-selected="true"] svg { opacity: 1; }
    .preview-tab-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 19px;
        height: 19px;
        padding: 0 5px;
        border-radius: 999px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-padrao);
        color: var(--texto-secundario);
        font-size: 0.7rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }

    #modalPreview [hidden] { display: none !important; }
    #modalPreview .preview-body {
        max-height: none;
        min-height: 0;
        padding: 20px 24px 22px;
        overflow-y: auto;
        overscroll-behavior: contain;
        scrollbar-width: thin;
        scrollbar-color: var(--borda-foco) var(--bg-superficie-tabela);
        color-scheme: inherit;
    }
    #modalPreview .preview-body::-webkit-scrollbar { width: 6px; }
    #modalPreview .preview-body::-webkit-scrollbar-thumb { background: var(--borda-foco); border-radius: 6px; }
    #modalPreview .preview-body::-webkit-scrollbar-track { background: var(--bg-superficie-tabela); }

    /* ── Nota Fiscal / Comprovante adaptado ao laboratorista (aba Geral) ── */
    .nota-fiscal-lab {
        position: relative;
        padding: 20px 22px;
        border-radius: 16px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-forte);
        box-shadow: inset 0 3px 0 var(--bg-acao-primaria);
    }
    .nota-fiscal-lab.is-atrasado {
        box-shadow: inset 0 3px 0 var(--cor-erro);
    }
    .nf-lab-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 14px;
    }
    .nf-lab-marca {
        display: block;
        font-family: ui-monospace, 'Cascadia Mono', 'Consolas', monospace;
        font-size: 0.96rem;
        font-weight: 800;
        letter-spacing: 0.14em;
        color: var(--texto-principal);
    }
    .nf-lab-sub {
        display: block;
        font-size: 0.72rem;
        color: var(--texto-auxiliar);
        text-transform: uppercase;
        letter-spacing: 0.06em;
        margin-top: 2px;
    }
    .nf-lab-codigo {
        padding: 4px 10px;
        border-radius: 999px;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-controle);
        color: var(--texto-medio);
        font-family: ui-monospace, 'Cascadia Mono', 'Consolas', monospace;
        font-size: 0.75rem;
        font-weight: 700;
        white-space: nowrap;
    }
    .nf-lab-meta {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px 16px;
        font-size: 0.83rem;
    }
    .nf-lab-meta span {
        display: block;
        font-size: 0.69rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--texto-auxiliar);
    }
    .nf-lab-meta strong {
        display: block;
        margin-top: 3px;
        color: var(--texto-principal);
        font-weight: 700;
        overflow-wrap: anywhere;
    }
    .nf-lab-div {
        border: 0;
        border-top: 1px dashed var(--borda-forte);
        margin: 15px 0;
    }
    .nf-lab-secao-topo {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 10px;
    }
    .nf-lab-secao-topo h3 {
        font-size: 0.72rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: var(--texto-secundario);
        margin: 0;
    }
    .nf-lab-contagem {
        font-family: ui-monospace, 'Cascadia Mono', 'Consolas', monospace;
        font-size: 0.74rem;
        color: var(--texto-auxiliar);
    }
    .nf-lab-link {
        border: 0;
        background: transparent;
        padding: 0;
        color: var(--link-cor);
        font: inherit;
        font-size: 0.76rem;
        font-weight: 700;
        text-decoration: underline;
        text-underline-offset: 3px;
        cursor: pointer;
    }
    .nf-lab-link:hover { opacity: 0.82; }
    .nf-lab-datas-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }
    .nf-lab-data-box {
        padding: 10px 12px;
        border-radius: 10px;
        background-color: var(--bg-cabecalho-tabela);
        border: 1px solid var(--borda-padrao);
    }
    .nf-lab-data-box span {
        display: block;
        font-size: 0.69rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--texto-auxiliar);
    }
    .nf-lab-data-box strong {
        display: block;
        margin-top: 3px;
        font-size: 0.88rem;
        font-weight: 800;
        color: var(--texto-principal);
        font-variant-numeric: tabular-nums;
    }
    .nf-lab-pills {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 10px;
    }
    .nf-lab-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.74rem;
        font-weight: 700;
        background-color: var(--bg-sucesso-badge);
        border: 1px solid var(--borda-sucesso);
        color: var(--texto-sucesso);
    }
    .nf-lab-pill.alerta {
        background-color: var(--bg-alerta-badge);
        border-color: var(--borda-alerta);
        color: var(--texto-alerta);
    }
    .nf-lab-pill.erro {
        background-color: var(--bg-erro-card);
        border-color: var(--borda-erro);
        color: var(--texto-erro);
    }
    .nf-lab-itens {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
        max-height: 155px;
        overflow-y: auto;
    }
    .nf-lab-itens li {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        font-size: 0.85rem;
    }
    .nf-lab-item-nome {
        min-width: 0;
        color: var(--texto-principal);
        font-weight: 600;
        overflow-wrap: anywhere;
    }
    .nf-lab-item-qtd {
        font-family: ui-monospace, 'Cascadia Mono', 'Consolas', monospace;
        font-size: 0.8rem;
        font-weight: 800;
        color: var(--texto-principal);
        padding: 2px 8px;
        border-radius: 6px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-padrao);
        flex-shrink: 0;
    }
    .nf-lab-rodape {
        font-size: 0.78rem;
        color: var(--texto-secundario);
        line-height: 1.5;
    }

    .preview-section + .preview-section { border-top: 1px solid var(--borda-padrao); padding-top: 20px; margin-top: 20px; }
    #modalPreview .preview-subtitle {
        color: var(--texto-secundario);
        font-size: 0.75rem;
        margin: 0 0 12px;
    }
    .preview-section-heading { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; }
    .preview-item-count { color: var(--texto-suave); font-size: 0.78rem; text-align: right; }
    #modalPreview .preview-items-list { padding-bottom: 0; }
    #modalPreview .preview-item { padding: 12px 14px; gap: 14px; }
    #modalPreview a.preview-item { text-decoration: none; color: inherit; transition: border-color 0.16s, background-color 0.16s; }
    #modalPreview a.preview-item:hover { border-color: var(--borda-foco); background-color: var(--bg-controle); }
    #modalPreview .preview-item-nome {
        white-space: normal;
        overflow: visible;
        text-overflow: clip;
        overflow-wrap: anywhere;
        line-height: 1.45;
        margin: 0;
    }
    #modalPreview .preview-item-qtd { color: var(--texto-suave); font-size: 0.8rem; line-height: 1.45; margin-top: 4px; }
    #modalPreview .preview-msg-box { padding: 14px 16px; font-size: 0.88rem; line-height: 1.65; }
    #modalPreview .preview-msg-box.is-negacao {
        border-color: var(--borda-erro);
        background-color: var(--bg-erro-sutil);
        color: var(--texto-erro);
    }
    #modalPreview .preview-empty { color: var(--texto-suave); padding: 16px 0; text-align: center; }
    #modalPreview .preview-close {
        padding: 14px 24px;
        border-top: 1px solid var(--borda-padrao);
        background: var(--bg-subpainel);
        flex-shrink: 0;
    }
    #modalPreview :focus-visible { outline: 2px solid var(--borda-destaque); outline-offset: 2px; }
    @media (max-width: 520px) {
        #modalPreview { padding: 10px; }
        #modalPreview .preview-box { max-height: calc(100dvh - 20px); border-radius: 18px; }
        #modalPreview .preview-header { padding: 16px 16px 12px; gap: 12px; }
        #modalPreview .preview-body { padding: 16px; }
        #modalPreview .preview-close { padding: 12px 16px; }
        .preview-tab { font-size: 0.78rem; gap: 5px; padding: 0 6px; }
        .preview-tab svg { display: none; }
        .nota-fiscal-lab { padding: 16px; }
        .nf-lab-meta, .nf-lab-datas-grid { grid-template-columns: 1fr; gap: 10px; }
        #modalPreview .preview-item { align-items: flex-start; padding: 12px; gap: 12px; }
        #modalPreview .preview-item-img,
        #modalPreview .preview-item-placeholder { width: 44px; height: 44px; }
    }

    .btn-confirmar-renov,
    .btn-discordar-renov {
        padding: 9px 18px;
        border-radius: 10px;
        border: none;
        font-size: 0.85rem;
        font-weight: 700;
        color: var(--texto-principal);
        cursor: pointer;
        font-family: inherit;
        transition: filter 0.15s;
    }

    .btn-confirmar-renov {
        background-color: var(--cor-sucesso-forte);
    }

    .btn-discordar-renov {
        background-color: var(--cor-erro-forte);
    }

    .btn-confirmar-renov:hover,
    .btn-discordar-renov:hover {
        filter: brightness(1.08);
    }

    /* ── Modal avaliar devolução (finalizar pedido) ── */
    #modalFinalizar .preview-box {
        max-width: 620px;
        max-height: calc(100vh - 40px);
        max-height: calc(100dvh - 40px);
        display: flex;
        flex-direction: column;
    }
    #modalFinalizar .preview-header {
        align-items: stretch;
        gap: 6px;
        padding: 22px 24px 18px;
        flex-shrink: 0;
    }
    #modalFinalizar .preview-body {
        max-height: none;
        min-height: 0;
        padding: 20px 24px;
        overflow-y: auto;
        overscroll-behavior: contain;
    }
    #modalFinalizar .preview-close {
        padding: 16px 24px;
        border-top: 1px solid var(--borda-padrao);
        background: var(--bg-subpainel);
        flex-shrink: 0;
    }
    .fin-lead {
        font-size: 0.85rem;
        color: var(--texto-secundario);
        line-height: 1.5;
        margin: 0 0 16px;
    }
    .fin-items-list {
        display: flex;
        flex-direction: column;
        gap: 14px;
    }
    .fin-item-card {
        background-color: var(--bg-cabecalho-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 14px;
        padding: 14px 16px;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .fin-item-head {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .fin-item-thumb {
        width: 44px;
        height: 44px;
        border-radius: 8px;
        object-fit: cover;
        background-color: var(--bg-controle);
        flex-shrink: 0;
    }
    .fin-item-thumb-ph {
        width: 44px;
        height: 44px;
        border-radius: 8px;
        background-color: var(--bg-controle);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .fin-item-nome {
        font-size: 0.92rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin: 0;
    }
    .fin-item-qtd {
        font-size: 0.78rem;
        color: var(--texto-suave);
        margin: 3px 0 0;
    }
    .fin-faces {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 8px;
    }
    .fin-face-btn {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 5px;
        padding: 11px 8px;
        border-radius: 12px;
        border: 1.5px solid var(--borda-padrao);
        background-color: var(--bg-superficie);
        color: var(--texto-secundario);
        cursor: pointer;
        font-family: inherit;
        transition: border-color 0.15s, background-color 0.15s, color 0.15s, transform 0.1s;
    }
    .fin-face-btn:hover {
        border-color: var(--borda-foco);
        color: var(--texto-principal);
    }
    .fin-face-btn svg {
        width: 28px;
        height: 28px;
    }
    .fin-face-label {
        font-size: 0.8rem;
        font-weight: 700;
        line-height: 1.2;
    }
    .fin-face-sub {
        font-size: 0.7rem;
        opacity: 0.82;
        line-height: 1.2;
        text-align: center;
    }
    .fin-face-btn[data-nota="feliz"].ativo {
        border-color: var(--cor-sucesso-forte);
        background-color: var(--bg-sucesso-badge);
        color: var(--texto-sucesso);
    }
    .fin-face-btn[data-nota="meio"].ativo {
        border-color: var(--cor-alerta);
        background-color: var(--bg-alerta-badge);
        color: var(--texto-alerta);
    }
    .fin-face-btn[data-nota="triste"].ativo {
        border-color: var(--cor-erro);
        background-color: var(--bg-erro-card);
        color: var(--texto-erro);
    }
    .fin-detalhes {
        display: grid;
        gap: 10px;
        padding: 12px;
        border-radius: 10px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
    }
    .fin-detalhes[hidden] { display: none !important; }
    .fin-detalhes-row {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }
    .fin-detalhes label {
        display: block;
        font-size: 0.76rem;
        font-weight: 600;
        color: var(--texto-secundario);
        margin-bottom: 5px;
    }
    .fin-detalhes input,
    .fin-detalhes select {
        width: 100%;
        padding: 9px 11px;
        border-radius: 8px;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-campo);
        color: var(--texto-principal);
        font-size: 0.84rem;
        font-family: inherit;
        outline: none;
    }
    .fin-detalhes input:focus,
    .fin-detalhes select:focus {
        border-color: var(--borda-foco);
    }
    .fin-split-hint {
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--texto-medio);
        margin: 0;
    }
    .btn-confirmar-devolucao {
        padding: 10px 22px;
        background-color: var(--cor-sucesso-forte);
        border: none;
        border-radius: 10px;
        color: #ffffff;
        font-size: 0.88rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        transition: filter 0.15s;
    }
    .btn-confirmar-devolucao:hover { filter: brightness(1.08); }
    @media (max-width: 520px) {
        .fin-faces { grid-template-columns: 1fr; }
        .fin-detalhes-row { grid-template-columns: 1fr; }
    }

    /* ── Modal de E-mail Automático de Atraso ── */
    .nota-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 350;
        align-items: center;
        justify-content: center;
        padding: 18px;
    }

    .nota-overlay.open { display: flex; }

    .nota-box {
        width: 100%;
        max-width: 590px;
        max-height: calc(100vh - 36px);
        max-height: calc(100dvh - 36px);
        background-color: var(--bg-superficie-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        overflow: hidden;
        display: flex;
        flex-direction: column;
    }

    .nota-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 18px 22px;
        border-bottom: 1px solid var(--borda-card);
        background-color: var(--bg-subpainel);
        flex-shrink: 0;
    }

    .nota-header-left {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .nota-avatar {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        object-fit: cover;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        flex-shrink: 0;
    }

    .nota-avatar-placeholder {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-auxiliar);
        flex-shrink: 0;
    }

    .nota-header-text { min-width: 0; }

    .nota-nome {
        color: var(--texto-principal);
        font-size: 0.96rem;
        font-weight: 700;
        margin: 0 0 3px;
        overflow-wrap: anywhere;
    }

    .nota-prazo {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        color: var(--texto-erro);
        font-size: 0.78rem;
        font-weight: 700;
        margin: 0;
    }

    .nota-chat {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        padding: 18px 22px;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    .nota-empty {
        color: var(--texto-auxiliar);
        font-size: 0.86rem;
        text-align: center;
        padding: 24px 0;
    }

    .atraso-status-bar {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        padding: 12px 14px;
        border-radius: 12px;
        border: 1px solid var(--borda-padrao);
        background-color: var(--bg-subpainel);
        font-size: 0.81rem;
        line-height: 1.45;
    }

    .atraso-status-bar.ok {
        border-color: var(--borda-sucesso);
        background-color: var(--bg-sucesso-sutil);
        color: var(--texto-sucesso);
    }

    .atraso-status-bar.warn {
        border-color: var(--borda-alerta);
        background-color: var(--bg-alerta-sutil);
        color: var(--texto-alerta);
    }

    .atraso-status-bar.err {
        border-color: var(--borda-erro);
        background-color: var(--bg-erro-sutil);
        color: var(--texto-erro);
    }

    .atraso-status-info {
        display: flex;
        align-items: flex-start;
        gap: 9px;
        flex: 1;
        min-width: 0;
    }

    .atraso-status-info svg {
        width: 17px;
        height: 17px;
        flex-shrink: 0;
        margin-top: 1px;
    }

    .atraso-status-info strong {
        display: block;
        font-size: 0.83rem;
        margin-bottom: 2px;
    }

    .btn-reenviar-email {
        padding: 6px 12px;
        border-radius: 8px;
        border: 1px solid var(--borda-erro);
        background-color: var(--cor-erro-forte);
        color: #ffffff;
        font-size: 0.76rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .btn-reenviar-email:hover:not(:disabled) { background-color: var(--cor-erro-hover); }
    .btn-reenviar-email:disabled { opacity: 0.6; cursor: wait; }

    .atraso-email-card {
        border-radius: 14px;
        border: 1px solid var(--borda-padrao);
        border-top: 3px solid var(--cor-erro);
        background-color: var(--bg-superficie);
        overflow: hidden;
    }

    .atraso-email-meta {
        padding: 14px 16px 12px;
        background-color: var(--bg-subpainel);
        border-bottom: 1px solid var(--borda-card);
        display: flex;
        flex-direction: column;
        gap: 5px;
        font-size: 0.79rem;
        color: var(--texto-secundario);
    }

    .atraso-email-meta-row {
        display: flex;
        gap: 8px;
        align-items: baseline;
    }

    .atraso-email-meta-row span {
        color: var(--texto-auxiliar);
        font-weight: 600;
        min-width: 62px;
        flex-shrink: 0;
    }

    .atraso-email-meta-row strong {
        color: var(--texto-principal);
        font-weight: 700;
        overflow-wrap: anywhere;
    }

    .atraso-email-body {
        padding: 16px 18px 18px;
        display: flex;
        flex-direction: column;
        gap: 13px;
        font-size: 0.85rem;
        line-height: 1.6;
        color: var(--texto-medio);
    }

    .atraso-email-body p { margin: 0; }

    .atraso-email-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }

    .atraso-email-kv {
        padding: 9px 11px;
        border-radius: 10px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-card);
    }

    .atraso-email-kv span {
        display: block;
        font-size: 0.68rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--texto-auxiliar);
        margin-bottom: 2px;
    }

    .atraso-email-kv strong {
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--texto-principal);
    }

    .atraso-email-kv strong.erro { color: var(--cor-erro-claro); }

    .atraso-email-itens {
        padding: 10px 12px;
        border-radius: 10px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-card);
    }

    .atraso-email-itens-titulo {
        font-size: 0.69rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--texto-auxiliar);
        margin: 0 0 6px;
    }

    .atraso-email-itens ul {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 4px;
        font-size: 0.82rem;
        color: var(--texto-principal);
    }

    .atraso-email-callout {
        padding: 12px 14px;
        border-radius: 10px;
        border: 1px solid var(--borda-erro);
        border-left: 4px solid var(--cor-erro);
        background-color: var(--bg-erro-sutil);
        color: var(--texto-erro);
        font-size: 0.82rem;
        line-height: 1.55;
    }

    .atraso-email-callout strong {
        display: block;
        margin-bottom: 4px;
        font-size: 0.84rem;
    }

    .nota-form {
        padding: 14px 22px;
        border-top: 1px solid var(--borda-card);
        background-color: var(--bg-subpainel);
        flex-shrink: 0;
    }

    .nota-erro {
        margin: 0 0 10px;
        color: var(--cor-erro-claro);
        font-size: 0.8rem;
    }

    .nota-erro:empty { display: none; }

    .nota-actions {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
    }

    .btn-nota-email-direto {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 9px 15px;
        border-radius: 10px;
        border: 1px solid var(--borda-info);
        background-color: var(--bg-info-icone);
        color: var(--texto-info-icone);
        font-size: 0.83rem;
        font-weight: 700;
        text-decoration: none;
        transition: background-color 0.15s, border-color 0.15s;
    }

    .btn-nota-email-direto:hover {
        background-color: var(--bg-info-hover);
        border-color: var(--cor-primaria);
        color: var(--texto-info);
    }

    .btn-nota-email-direto svg { width: 15px; height: 15px; flex-shrink: 0; }

    .btn-nota-cancelar {
        margin-left: auto;
        border-radius: 10px;
        padding: 9px 20px;
        font-size: 0.84rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        background: none;
        color: var(--texto-suave);
        border: 1px solid var(--borda-forte);
        transition: border-color 0.15s, color 0.15s;
    }

    .btn-nota-cancelar:hover { border-color: var(--borda-foco); color: var(--texto-principal); }

    /* ── Animação de arquivar card ───────── */
    .pedido-card.arquivando {
        opacity: 0;
        transform: translateX(20px);
        transition: opacity 0.3s ease, transform 0.3s ease;
    }

    /* ── Responsivo ───────────────────────── */
    @media (max-width: 900px) {
        .main { padding: 24px 18px 60px; }
        .page-title { font-size: 2.1rem; }
        .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .pedido-card { flex-wrap: wrap; padding: 18px; gap: 14px; }
        .toolbar { gap: 10px; margin-bottom: 22px; }
        .search-wrap { max-width: 100%; flex: 1 1 100%; }
        .toolbar-select { flex: 1; }
    }

    @media (max-width: 560px) {
        .page-header { flex-wrap: wrap; }
        .kpi-card { padding: 14px 15px; }
        .kpi-val { font-size: 1.65rem; }
        .pedido-actions {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
            padding-top: 10px;
            border-top: 1px solid var(--borda-sutil);
        }
        .pedido-actions .status-badge,
        .pedido-actions .btn-em-atraso,
        .pedido-actions .pedido-bloqueado {
            flex: 1 1 auto;
            text-align: center;
        }
        .atendimento-wrap { width: 100%; justify-content: space-between; }
        .atraso-email-grid { grid-template-columns: 1fr; }
        .nota-header, .nota-chat, .nota-form { padding-left: 16px; padding-right: 16px; }
    }
</style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="./index.php" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <div class="nav-actions">

        <!-- Usuário + dropdown -->
        <div class="nav-user" id="navUser">
            <button class="nav-user-btn" onclick="toggleUserDropdown()" aria-haspopup="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <div class="greeting">
                    <span>Bem vindo,</span>
                    <strong><?= htmlspecialchars($usuario_nome) ?>!</strong>
                </div>
            </button>

            <div class="dropdown" role="menu">
                <?php require __DIR__ . '/../includes/menu_perfil.php'; ?>
                <?php $notificacoesPerfil = './notificacao.php'; require __DIR__ . '/../includes/menu_notificacoes.php'; ?>
                <a href="../logout.php" role="menuitem">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    Logout
                </a>
            </div>
        </div>

    </div>
</nav>

<!-- ══════════════════ MODAL — NEGAR PEDIDO ══════════════════ -->
<div class="modal-overlay" id="modalNegar" role="dialog" aria-modal="true" aria-labelledby="modalNegarTitulo">
    <div class="modal-box">
        <h2 class="modal-title" id="modalNegarTitulo">Negar pedido</h2>
        <p class="modal-desc">
            Informe o motivo da negação. <strong>O estudante será notificado</strong> com a justificativa.
        </p>

        <form method="POST" action="./acessar.php" id="formNegar">
            <?= csrfCampoInput() ?>
            <input type="hidden" name="action" value="negar">
            <input type="hidden" name="id_pedido" id="modalNegarId" value="">

            <label class="modal-label" for="justificativaInput">Justificativa *</label>
            <textarea
                class="modal-textarea"
                id="justificativaInput"
                name="justificativa"
                placeholder="Ex.: Item indisponível no estoque no momento..."
                maxlength="300"
            ></textarea>
            <div class="modal-textarea-meta">
                <p class="modal-hint" id="modalHint">Obrigatório para prosseguir.</p>
                <span class="modal-textarea-contador" id="justificativaContador">0/300</span>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn-cancelar-modal" onclick="fecharModalNegar()">Cancelar</button>
                <button type="submit" class="btn-confirmar-negar">Confirmar negação</button>
            </div>
        </form>
    </div>
</div>

<!-- ══════════════════ MODAL — PREVIEW PEDIDO (3 CHAVES) ══════════════════ -->
<div class="preview-overlay" id="modalPreview" role="dialog" aria-modal="true" aria-labelledby="previewTitulo" aria-hidden="true">
    <div class="preview-box">
        <div class="preview-header">
            <div class="preview-title-row">
                <div>
                    <p class="preview-eyebrow">Detalhes do pedido</p>
                    <h2 class="preview-title" id="previewTitulo">Pedido</h2>
                </div>
                <div class="preview-head-right">
                    <div class="preview-status-group">
                        <span class="status-badge" id="previewStatus"></span>
                        <button type="button" class="btn-info-finalizado" id="previewInfoFinalizadoBtn" hidden aria-expanded="false" aria-controls="previewInfoFinalizadoBox" title="Ver avaliação da devolução" aria-label="Ver avaliação da devolução">i</button>
                    </div>
                    <button type="button" class="preview-x-btn" onclick="fecharPreview()" aria-label="Fechar detalhes">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>
            </div>
            <div class="preview-requester">
                <div id="previewFoto"></div>
                <div class="preview-requester-info">
                    <p class="preview-nome" id="previewNome"></p>
                    <p class="preview-cadastro" id="previewCadastro" hidden></p>
                </div>
            </div>
            <div class="preview-tabs" id="previewTabs" role="tablist" aria-label="Seções do pedido">
                <span class="preview-tab-thumb" id="previewTabThumb" aria-hidden="true"></span>
                <button type="button" class="preview-tab" id="tabBtnGeral" role="tab" aria-selected="true" aria-controls="tabPanelGeral" data-tab="geral">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                    <span>Geral</span>
                </button>
                <button type="button" class="preview-tab" id="tabBtnDescricao" role="tab" aria-selected="false" aria-controls="tabPanelDescricao" data-tab="descricao">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                    <span>Descrição</span>
                    <span class="preview-tab-badge" id="previewTabItensBadge">0</span>
                </button>
                <button type="button" class="preview-tab" id="tabBtnAgenda" role="tab" aria-selected="false" aria-controls="tabPanelAgenda" data-tab="agenda">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    <span>Agenda</span>
                </button>
            </div>
        </div>

        <div class="preview-body" id="previewBodyScroll">
            <!-- ── CHAVE 1: GERAL (Comprovante / Nota Fiscal adaptada ao laboratorista) ── -->
            <div class="preview-tab-panel" id="tabPanelGeral" role="tabpanel" aria-labelledby="tabBtnGeral">
                <div class="info-finalizado-box" id="previewInfoFinalizadoBox" hidden></div>

                <div class="preview-atraso-alert" id="previewAtrasoAlert" hidden>
                    <div class="preview-atraso-alert-text">
                        <span class="atraso-dot" aria-hidden="true"></span>
                        <span id="previewAtrasoTexto"></span>
                    </div>
                    <button type="button" class="preview-atraso-btn" id="previewAtrasoBtn" hidden>
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                        <span>Em atraso</span>
                    </button>
                </div>

                <article class="nota-fiscal-lab" id="previewNotaFiscal" aria-label="Comprovante do pedido">
                    <header class="nf-lab-header">
                        <div>
                            <span class="nf-lab-marca">C.I.R.C.U.I.T.O.</span>
                            <span class="nf-lab-sub">Comprovante de atendimento</span>
                        </div>
                        <span class="nf-lab-codigo" id="nfLabCodigo">#000</span>
                    </header>

                    <div class="nf-lab-meta">
                        <div><span>Solicitante</span><strong id="nfLabSolicitante">—</strong></div>
                        <div><span>Laboratorista</span><strong id="nfLabResponsavel">—</strong></div>
                        <div><span>Solicitado em</span><strong id="nfLabCriacao">—</strong></div>
                        <div><span>Última atualização</span><strong id="nfLabAtualizacao">—</strong></div>
                    </div>

                    <hr class="nf-lab-div">

                    <div>
                        <div class="nf-lab-secao-topo">
                            <h3>Período do empréstimo</h3>
                            <button type="button" class="nf-lab-link" onclick="selecionarAbaPreview('agenda')">Ver agenda →</button>
                        </div>
                        <div class="nf-lab-datas-grid">
                            <div class="nf-lab-data-box" id="nfLabRetiradaPrevWrap">
                                <span>Retirada prevista</span>
                                <strong id="nfLabRetiradaPrev">—</strong>
                            </div>
                            <div class="nf-lab-data-box">
                                <span>Devolução prevista</span>
                                <strong id="nfLabDevolucaoPrev">—</strong>
                            </div>
                            <div class="nf-lab-data-box" id="nfLabRetiradaRealWrap" hidden>
                                <span>Retirado em</span>
                                <strong id="nfLabRetiradaReal">—</strong>
                            </div>
                            <div class="nf-lab-data-box" id="nfLabDevolucaoRealWrap" hidden>
                                <span>Devolvido em</span>
                                <strong id="nfLabDevolucaoReal">—</strong>
                            </div>
                            <div class="nf-lab-data-box" id="nfLabDataPropostaWrap" hidden>
                                <span>Data proposta pelo aluno</span>
                                <strong id="nfLabDataProposta">—</strong>
                            </div>
                        </div>
                        <div class="nf-lab-pills">
                            <span class="nf-lab-pill" id="nfLabDuracao">—</span>
                            <span class="nf-lab-pill alerta" id="nfLabAlertaLongo" hidden>Acima de 2 semanas</span>
                            <span class="nf-lab-pill erro" id="nfLabAlertaAtraso" hidden>Em atraso</span>
                        </div>
                    </div>

                    <hr class="nf-lab-div">

                    <div>
                        <div class="nf-lab-secao-topo">
                            <h3>Materiais solicitados</h3>
                            <div style="display:flex;align-items:center;gap:10px;">
                                <span class="nf-lab-contagem" id="nfLabItensResumo">—</span>
                                <button type="button" class="nf-lab-link" onclick="selecionarAbaPreview('descricao')">Ver descrição →</button>
                            </div>
                        </div>
                        <ul class="nf-lab-itens" id="nfLabItensLista"></ul>
                    </div>

                    <hr class="nf-lab-div">

                    <footer class="nf-lab-rodape" id="nfLabRodape">
                        Registro operacional do Laboratório de Hardware · IFFar Campus Frederico Westphalen.
                    </footer>
                </article>
            </div>

            <!-- ── CHAVE 2: DESCRIÇÃO (Itens solicitados + Motivo) ── -->
            <div class="preview-tab-panel" id="tabPanelDescricao" role="tabpanel" aria-labelledby="tabBtnDescricao" hidden>
                <section class="preview-section" aria-labelledby="previewItensTitulo">
                    <div class="preview-section-heading">
                        <h3 class="preview-subtitle" id="previewItensTitulo">Itens solicitados</h3>
                        <span class="preview-item-count" id="previewItensTotal"></span>
                    </div>
                    <div class="preview-items-list" id="previewItems"></div>
                </section>

                <section class="preview-section" id="previewJustificativaWrap" aria-labelledby="previewJustificativaTitulo">
                    <h3 class="preview-subtitle" id="previewJustificativaTitulo">Motivo do pedido</h3>
                    <div id="previewJustificativa" class="preview-msg-box"></div>
                </section>

                <section class="preview-section" id="previewNegacaoWrap" aria-labelledby="previewNegacaoTitulo" hidden>
                    <h3 class="preview-subtitle" id="previewNegacaoTitulo">Justificativa da negação</h3>
                    <div id="previewNegacaoTexto" class="preview-msg-box is-negacao"></div>
                </section>

                <section class="preview-section" id="previewMsgWrap" aria-labelledby="previewMensagemTitulo" hidden>
                    <h3 class="preview-subtitle" id="previewMensagemTitulo">Observações adicionais</h3>
                    <div id="previewMensagemAluno" class="preview-msg-box"></div>
                </section>
            </div>

            <!-- ── CHAVE 3: AGENDA (Apenas o calendário do período solicitado) ── -->
            <div class="preview-tab-panel" id="tabPanelAgenda" role="tabpanel" aria-labelledby="tabBtnAgenda" hidden>
                <section class="preview-section" id="previewCalendarioSection" aria-labelledby="previewCalendarioTitulo">
                    <div class="pedido-cal-head">
                        <h3 class="preview-subtitle" id="previewCalendarioTitulo" style="margin:0;">Agenda do empréstimo</h3>
                        <span class="pedido-cal-pill" id="previewCalendarioDias"></span>
                    </div>
                    <div id="previewCalendario"></div>
                </section>
                <p class="preview-empty" id="previewCalendarioVazio" hidden>
                    Este pedido não possui datas agendadas no calendário.
                </p>
            </div>
        </div>

        <div class="preview-close">
            <button type="button" class="btn-fechar-preview" id="previewFechar" onclick="fecharPreview()">Fechar</button>
        </div>
    </div>
</div>

<div class="preview-overlay" id="modalRenovacaoPedido" role="dialog" aria-modal="true" aria-label="Proposta de extensão">
    <div class="preview-box">
        <div class="preview-header" id="renovHeader"></div>
        <div class="preview-body">
            <p class="preview-subtitle">Itens solicitados</p>
            <div class="preview-items-list" id="renovItems"></div>

            <div class="preview-msg-wrap">
                <p class="preview-msg-title">Intervenção de data</p>
                <div id="renovIntervencao" class="preview-msg-box"></div>
                <div id="renovDataSeteMais" class="preview-date-highlight"></div>
            </div>

            <div class="preview-msg-wrap">
                <p class="preview-msg-title">Proposta</p>
                <div id="renovProposta" class="preview-msg-box"></div>
            </div>
        </div>
        <div class="preview-close">
            <form method="POST" action="./acessar.php" id="formConcordarRenovacao" style="margin:0;">
                <?= csrfCampoInput() ?>
                <input type="hidden" name="action" value="aprovar">
                <input type="hidden" name="id_pedido" id="renovConcordarId" value="">
                <button type="submit" class="btn-confirmar-renov">Concordar</button>
            </form>
            <form method="POST" action="./acessar.php" id="formDiscordarRenovacao" style="margin:0;">
                <?= csrfCampoInput() ?>
                <input type="hidden" name="action" value="negar">
                <input type="hidden" name="id_pedido" id="renovDiscordarId" value="">
                <input type="hidden" name="justificativa" value="Proposta de extensão não aprovada.">
                <button type="submit" class="btn-discordar-renov">Discordar</button>
            </form>
            <button class="btn-fechar-preview" onclick="fecharRenovacaoPedido()">Fechar</button>
        </div>
    </div>
</div>

<!-- ══════════════════ MODAL — COMUNICADO AUTOMÁTICO DE ATRASO ══════════════════ -->
<div class="nota-overlay" id="modalNotaAtraso" role="dialog" aria-modal="true" aria-label="Comunicado automático de atraso">
    <div class="nota-box">
        <div class="nota-header" id="notaHeader">
            <!-- preenchido via JS -->
        </div>

        <div class="nota-chat" id="notaChat">
            <p class="nota-empty">Carregando comunicado automático...</p>
        </div>

        <div class="nota-form" id="formNotaAtraso">
            <p class="nota-erro" id="notaErro"></p>
            <div class="nota-actions">
                <a href="#" class="btn-nota-email-direto" id="notaEmailManualBtn" hidden>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    <span>Contatar por e-mail</span>
                </a>
                <button type="button" class="btn-nota-cancelar" onclick="fecharNotaAtraso()">Fechar</button>
            </div>
        </div>
    </div>
</div>

<!-- ══════════════════ MODAL — AVALIAR DEVOLUÇÃO ══════════════════ -->
<div class="preview-overlay" id="modalFinalizar" role="dialog" aria-modal="true" aria-labelledby="finTitulo" aria-hidden="true">
    <div class="preview-box">
        <div class="preview-header">
            <p class="preview-eyebrow" id="finSubtitulo">Registrar devolução</p>
            <h2 class="preview-title" id="finTitulo">Avaliar devolução</h2>
        </div>
        <form method="POST" action="./acessar.php" id="formFinalizar" style="display:flex;flex-direction:column;min-height:0;flex:1;">
            <?= csrfCampoInput() ?>
            <input type="hidden" name="action" value="finalizar">
            <input type="hidden" name="id_pedido" id="finPedidoId" value="">
            <input type="hidden" name="avaliacao_json" id="finAvaliacaoJson" value="[]">
            <div class="preview-body">
                <p class="fin-lead">
                    Como os materiais retornaram? Todos já vêm marcados como <strong>Sem problemas</strong> — altere apenas se algum precisou de manutenção ou veio danificado.
                </p>
                <div class="fin-items-list" id="finItemsList"></div>
            </div>
            <div class="preview-close">
                <button type="button" class="btn-fechar-preview" onclick="fecharModalFinalizar()">Cancelar</button>
                <button type="submit" class="btn-confirmar-devolucao" id="btnConfirmarDevolucao">Confirmar devolução</button>
            </div>
        </form>
    </div>
</div>

<!-- ══════════════════ CONTEÚDO ══════════════════ -->
<main class="main">

    <!-- Cabeçalho -->
    <div class="page-header">
        <div class="page-title-wrap">
            <h1 class="page-title">Pedidos</h1>
            <p class="page-subtitle">Acompanhe solicitações, aprovações, retiradas e devoluções do laboratório.</p>
        </div>
        <div class="header-actions">
            <a href="./arquivados.php" class="btn-arquivados-nav" title="Ver pedidos arquivados">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
                </svg>
                Arquivados
            </a>
            <a href="./index.php" class="btn-back" aria-label="Voltar">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="15 18 9 12 15 6"/>
                </svg>
            </a>
        </div>
    </div>

    <?php if ($db_ok):
        $urlKpi = static function (string $st) use ($busca): string {
            $q = [];
            if ($busca !== '') {
                $q['q'] = $busca;
            }
            if ($st !== '') {
                $q['status'] = $st;
            }
            return './acessar.php' . ($q ? '?' . http_build_query($q) : '');
        };
    ?>
    <!-- Resumo operacional (KPIs clicáveis) -->
    <div class="kpi-grid" aria-label="Resumo dos pedidos">
        <a href="<?= htmlspecialchars($urlKpi('')) ?>" class="kpi-card<?= $filtro === '' ? ' ativo' : '' ?>">
            <span class="kpi-label">Total de pedidos</span>
            <strong class="kpi-val"><?= $kpiTotal ?></strong>
        </a>
        <a href="<?= htmlspecialchars($urlKpi('aguardando')) ?>" class="kpi-card<?= $filtro === 'aguardando' ? ' ativo' : '' ?>">
            <span class="kpi-label">Aguardando análise</span>
            <strong class="kpi-val blue"><?= $kpiAguardando ?></strong>
        </a>
        <a href="<?= htmlspecialchars($urlKpi('andamento')) ?>" class="kpi-card<?= $filtro === 'andamento' ? ' ativo' : '' ?>">
            <span class="kpi-label">Em andamento</span>
            <strong class="kpi-val green"><?= $kpiAndamento ?></strong>
        </a>
        <a href="<?= htmlspecialchars($urlKpi('atrasados')) ?>" class="kpi-card<?= $kpiAtrasados > 0 ? ' alerta-atraso' : '' ?><?= in_array($filtro, ['atrasados', 'em-atraso'], true) ? ' ativo' : '' ?>">
            <span class="kpi-label">Em atraso</span>
            <strong class="kpi-val<?= $kpiAtrasados > 0 ? ' red' : '' ?>"><?= $kpiAtrasados ?></strong>
        </a>
    </div>
    <?php endif; ?>

    <!-- Alerta de erro: justificativa ausente -->
    <?php if ($erro === 'justificativa'): ?>
    <div class="alert-erro">
        Justificativa obrigatória ao negar um pedido. Por favor, preencha o campo antes de confirmar.
    </div>
    <?php elseif ($erro === 'estoque'): ?>
    <div class="alert-erro">
        Não foi possível ajustar a reserva. Confira o estoque dos componentes do pedido.
    </div>
    <?php elseif ($erro === 'bloqueado'): ?>
    <div class="alert-erro">
        Este pedido já está em atendimento por outro laboratorista ou sua sessão não possui permissão para alterar este item.
    </div>
    <?php elseif ($erro === 'periodo_encerrado'): ?>
    <div class="alert-erro">
        O prazo de devolução já chegou. Negue o pedido pendente ou cancele a reserva se o material ainda não foi retirado.
    </div>
    <?php elseif ($erro === 'retirada_antecipada'): ?>
    <div class="alert-erro">
        A retirada só pode ser registrada a partir do dia previsto.
    </div>
    <?php elseif ($erro === 'situacao_pedido' || $erro === 'alteracao'): ?>
    <div class="alert-erro">
        Não foi possível concluir a ação. Confira a situação atual do pedido e tente novamente.
    </div>
    <?php endif; ?>

    <!-- Barra de busca + filtro unificada -->
    <form method="GET" action="./acessar.php" class="toolbar">
        <div class="search-wrap">
            <input
                type="text"
                name="q"
                placeholder="Pesquisar por estudante, matrícula ou nº do pedido..."
                value="<?= htmlspecialchars($busca) ?>"
                autocomplete="off"
            >
            <button type="submit" aria-label="Buscar">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2.5"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
                </svg>
            </button>
        </div>

        <select name="status" id="filtroStatus" class="toolbar-select" aria-label="Filtrar por status" onchange="this.form.submit()">
            <option value="">Todos os status</option>
            <option value="aguardando" <?= $filtro === 'aguardando' ? 'selected' : '' ?>>Aguardando análise</option>
            <option value="andamento" <?= $filtro === 'andamento' ? 'selected' : '' ?>>Em andamento (no prazo)</option>
            <option value="atrasados" <?= in_array($filtro, ['atrasados', 'em-atraso'], true) ? 'selected' : '' ?>>Em atraso</option>
            <optgroup label="Por etapa">
                <?php foreach ($status_map as $key => $info):
                    if ($key === 'em-atraso') continue;
                ?>
                    <option value="<?= htmlspecialchars($key) ?>" <?= $filtro === $key ? 'selected' : '' ?>>
                        <?= htmlspecialchars($info['label']) ?>
                    </option>
                <?php endforeach; ?>
            </optgroup>
        </select>

        <?php if ($busca !== '' || $filtro !== ''): ?>
            <a href="./acessar.php" class="btn-limpar-inline">Limpar</a>
        <?php endif; ?>
    </form>

    <!-- Lista de pedidos -->
    <div class="section-head">
        <h2 class="section-title">Histórico de pedidos</h2>
        <?php if ($db_ok): ?>
            <span class="section-count" id="pedidosTotal"><?= count($pedidos) ?> <?= count($pedidos) === 1 ? 'pedido' : 'pedidos' ?></span>
        <?php endif; ?>
    </div>

    <?php if (!$db_ok): ?>
    <div class="db-error">
        <h2>Banco de dados indisponível</h2>
        <p>Não foi possível carregar os pedidos. Verifique a conexão com o MySQL.</p>
    </div>

    <?php elseif (empty($pedidos)): ?>
    <p class="empty-state"><?= $pedidoAlvo ? 'O pedido da notificação não está mais disponível.' : 'Nenhum pedido encontrado' . ($busca !== '' || $filtro !== '' ? ' para os filtros aplicados' : '') . '.' ?></p>

    <?php else: ?>
    <div class="pedidos-list">
        <?php
            $pedidosPorAluno = [];
            foreach ($pedidos as $pedido) {
                $pedidosPorAluno[(int) $pedido['id_estudante']][] = $pedido;
            }
            $tzEmprestimo = new DateTimeZone('America/Sao_Paulo');
            $hojeDt = new DateTimeImmutable('today', $tzEmprestimo);
            $parseDia = static function (string $raw) use ($tzEmprestimo): ?DateTimeImmutable {
                $raw = trim($raw);
                if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
                    return null;
                }
                $iso = substr($raw, 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso)) {
                    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $iso, $tzEmprestimo);
                    if ($dt instanceof DateTimeImmutable) {
                        return $dt;
                    }
                }
                try {
                    return (new DateTimeImmutable($raw, $tzEmprestimo))->setTime(0, 0, 0);
                } catch (Throwable) {
                    return null;
                }
            };
        ?>
        <?php foreach ($pedidosPorAluno as $idEstudante => $pedidosAluno):
            $quantidadePedidos = count($pedidosAluno);
            $temPilha = $quantidadePedidos > 1;
            if ($temPilha) {
                usort($pedidosAluno, static fn (array $a, array $b): int =>
                    strcmp((string) $b['data_criacao_raw'], (string) $a['data_criacao_raw'])
                    ?: ((int) $b['id_pedido'] <=> (int) $a['id_pedido'])
                );
            }
        ?>
        <?php if ($temPilha): ?>
        <div class="pedido-grupo" data-aluno="<?= htmlspecialchars($pedidosAluno[0]['nome_estudante'], ENT_QUOTES) ?>">
            <div class="pedido-grupo-controle" hidden>
                <button type="button" class="pedido-grupo-toggle" aria-expanded="false" aria-controls="pedidos-aluno-<?= $idEstudante ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="4" y="3" width="16" height="12" rx="2"/><path d="M6 18h12M8 21h8"/>
                    </svg>
                    <span class="pedido-grupo-total"><?= $quantidadePedidos ?> pedidos</span>
                    <svg class="pedido-grupo-seta" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </button>
            </div>
            <div class="pedido-grupo-corpo">
                <div class="pedido-grupo-capa">
        <?php endif; ?>
        <?php foreach ($pedidosAluno as $indicePedido => $p):
            $status     = $p['status_pedido'] ?? 'pendente';
            $statusInfo = $status_map[$status] ?? ['label' => ucfirst($status), 'class' => 'pendente'];
            $numFmt     = sprintf('%03d', (int) ($p['numero_pedido'] ?? 0));
            $itensCard  = $itens_por_pedido[(int) $p['id_pedido']] ?? [];
            $itensJson  = htmlspecialchars(json_encode($itensCard, JSON_HEX_QUOT | JSON_HEX_APOS), ENT_QUOTES);
            $fotoEstud  = htmlspecialchars(resolverUrlImagem($p['foto_perfil_estudante'] ?? ''));
            $nomeEstud  = htmlspecialchars($p['nome_estudante'] ?? '');
            $msgAluno   = htmlspecialchars((string) ($p['mensagem_aluno'] ?? ''), ENT_QUOTES);
            $idLabResp  = (int) ($p['id_laboratorista_responsavel'] ?? 0);
            $fluxoLivre = (int) ($p['fluxo_livre_laboratoristas'] ?? 0) === 1;
            $nomeLabRespRaw = trim((string) ($p['nome_laboratorista_responsavel'] ?? ''));
            $nomeLabResp = $nomeLabRespRaw !== '' ? $nomeLabRespRaw : 'Outro laboratorista';
            $pedidoPego = !$fluxoLivre && $idLabResp > 0;
            $pedidoMeu = $pedidoPego && $laboratoristaId > 0 && $idLabResp === $laboratoristaId;
            $pedidoOutro = $pedidoPego && !$pedidoMeu;
            $dataPrevistaRaw = trim((string) ($p['data_devolucao_prevista'] ?? ''));
            $retiradaPrevistaRaw = trim((string) ($p['data_retirada_prevista'] ?? ''));
            $prazoVencidoSemRetirada = $retiradaPrevistaRaw !== '' && $dataPrevistaRaw !== ''
                && max($retiradaPrevistaRaw, $hojeEmprestimo) >= $dataPrevistaRaw;
            $dataCriacaoRaw = trim((string) ($p['data_criacao_raw'] ?? ''));
            $obsPrazo = (string) ($p['mensagem_aluno'] ?? '');
            $prazoCarrinho = '';
            $dataCarrinhoFmt = '';
            $propostaCarrinho = '';
            if (preg_match('/Prazo solicitado pelo estudante:\s*([^\.]+)(?:\.|$)/u', $obsPrazo, $mPrazoCarrinho)) {
                $prazoCarrinho = trim((string) ($mPrazoCarrinho[1] ?? ''));
            }
            if (preg_match('/^Prazo solicitado pelo estudante:[^.]+\. Data proposta:\s*([^\.]+)(?:\.|$)/u', $obsPrazo, $mDataCarrinho)) {
                $dataCarrinhoRaw = trim((string) ($mDataCarrinho[1] ?? ''));
                if ($dataCarrinhoRaw !== '') {
                    try {
                        $dataCarrinhoFmt = (new DateTimeImmutable($dataCarrinhoRaw))->format('d/m/Y');
                    } catch (Throwable) {
                        $dataCarrinhoFmt = $dataCarrinhoRaw;
                    }
                }
            }
            if (preg_match('/(?:Motivo do pedido|Proposta do aluno):\s*(.+)$/us', $obsPrazo, $mPropostaCarrinho)) {
                $propostaCarrinho = trim((string) ($mPropostaCarrinho[1] ?? ''));
            }

            $criadoDt = $parseDia($dataCriacaoRaw);
            $retiradaPrevistaDt = $parseDia($retiradaPrevistaRaw);
            $devolucaoPrevistaDt = $parseDia($dataPrevistaRaw);

            $dataLimiteAtraso = $devolucaoPrevistaDt;
            if ($dataLimiteAtraso === null && $criadoDt !== null) {
                $diasPrazoInf = 0;
                if ($prazoCarrinho !== '') {
                    $prazoTxt = mb_strtolower($prazoCarrinho);
                    if (str_contains($prazoTxt, '1 a 3')) {
                        $diasPrazoInf = 3;
                    } elseif (str_contains($prazoTxt, '3 a 5')) {
                        $diasPrazoInf = 5;
                    } elseif (str_contains($prazoTxt, '3 a 7')) {
                        $diasPrazoInf = 7;
                    } elseif (str_contains($prazoTxt, 'teste')) {
                        $diasPrazoInf = -1;
                    }
                }
                if ($diasPrazoInf !== 0) {
                    $dataLimiteAtraso = $criadoDt->modify('+' . $diasPrazoInf . ' days');
                }
            }

            $statusAtivoAtraso = in_array($status, ['em-andamento', 'em-atraso', 'renovacao-solicitada'], true);
            $pedidoAtrasado = ($status === 'em-atraso');
            $diasAtraso = 0;
            if ($statusAtivoAtraso && $dataLimiteAtraso !== null && $hojeDt > $dataLimiteAtraso) {
                $pedidoAtrasado = true;
                $diasAtraso = (int) $dataLimiteAtraso->diff($hojeDt)->days;
            }
            $mostrarOpcaoAtraso = $statusAtivoAtraso && ($pedidoMeu || $fluxoLivre);

            $periodoInicioDt = $retiradaPrevistaDt ?? $criadoDt;
            $periodoInicioLabel = $retiradaPrevistaDt !== null ? 'Retirada prevista' : 'Solicitado em';
            $periodoFimDt = $devolucaoPrevistaDt ?? $dataLimiteAtraso;
            $periodoInicioIso = '';
            $periodoFimIso = '';
            $prazoDias = null;
            $prazoMesmoDia = false;
            if ($periodoInicioDt !== null && $periodoFimDt !== null && $periodoFimDt >= $periodoInicioDt) {
                $periodoInicioIso = $periodoInicioDt->format('Y-m-d');
                $periodoFimIso = $periodoFimDt->format('Y-m-d');
                $diffDias = (int) $periodoInicioDt->diff($periodoFimDt)->days;
                $prazoDias = $diffDias === 0 ? 1 : $diffDias;
                $prazoMesmoDia = ($diffDias === 0);
            }

            $responsavelPreview = $nomeLabRespRaw !== ''
                ? $nomeLabRespRaw
                : ($fluxoLivre ? 'Livre para laboratoristas' : 'Aguardando atendimento');

            $totalUnidadesCard = 0;
            foreach ($itensCard as $ic) {
                $totalUnidadesCard += max(1, (int) ($ic['qtd_aprovada'] ?? $ic['qtd_solicitada'] ?? 1));
            }
            $totalMateriaisCard = count($itensCard);
            $emailEstudRaw = trim((string) ($p['email_estudante'] ?? ''));
            $motivoNegacaoRaw = trim((string) ($p['motivo_negacao'] ?? ''));

            $resumoPreview = htmlspecialchars(json_encode([
                'id_pedido' => (int) $p['id_pedido'],
                'numero' => $numFmt,
                'status' => $pedidoAtrasado ? 'Em atraso' : $statusInfo['label'],
                'status_raw' => $status,
                'status_classe' => $pedidoAtrasado ? 'em-atraso' : $statusInfo['class'],
                'matricula' => $p['matricula_estudante'] ?? '',
                'turma' => $p['turma_estudante'] ?? '',
                'email' => $emailEstudRaw,
                'data_criacao' => $dataCriacaoRaw,
                'data_atualizacao' => $p['data_fmt'] ?? '',
                'data_devolucao_prevista' => $dataPrevistaRaw,
                'data_retirada_prevista' => $p['data_retirada_prevista'] ?? '',
                'data_retirada_real' => $p['data_retirada_real'] ?? '',
                'data_devolucao_real' => $p['data_devolucao_real'] ?? '',
                'responsavel' => $responsavelPreview,
                'periodo_inicio' => $periodoInicioIso,
                'periodo_fim' => $periodoFimIso,
                'periodo_inicio_label' => $periodoInicioLabel,
                'prazo_dias' => $prazoDias,
                'prazo_mesmo_dia' => $prazoMesmoDia,
                'atrasado' => $pedidoAtrasado,
                'dias_atraso' => $diasAtraso,
                'pode_ver_nota_atraso' => $mostrarOpcaoAtraso,
                'motivo_negacao' => $motivoNegacaoRaw,
                'avaliacao_devolucao' => $avaliacao_por_pedido[(int) $p['id_pedido']] ?? null,
                'hoje' => $hojeEmprestimo,
            ], JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES);

            $renovacaoInfo = $renovacao_por_pedido[(int) $p['id_pedido']] ?? null;
            $temRenovacaoPendente = is_array($renovacaoInfo) && !empty($renovacaoInfo);
            $prazoRenov = (string) ($renovacaoInfo['prazo_opcao'] ?? '');
            $prazoTexto = [
                '1-3' => '1-3 dias',
                '3-5' => '3-5 dias',
                '3-7' => '3-7 dias',
                '7+' => '7+ dias',
            ][$prazoRenov] ?? 'tempo extra';
            $dataRenovRaw = trim((string) ($renovacaoInfo['data_solicitada'] ?? ''));
            $dataRenovFmt = '';
            if ($dataRenovRaw !== '') {
                try {
                    $dataRenovFmt = (new DateTimeImmutable($dataRenovRaw))->format('d/m/Y');
                } catch (Throwable) {
                    $dataRenovFmt = $dataRenovRaw;
                }
            }
            $justRenov = trim((string) ($renovacaoInfo['justificativa'] ?? ''));
            $pedidoEncerradoLab = in_array($status, ['finalizado', 'negado', 'cancelado'], true);
            $atendimentoInfo = '';
            if ($pedidoEncerradoLab) {
                if ($pedidoMeu) {
                    $atendimentoInfo = 'Atendido por você';
                } elseif ($pedidoOutro) {
                    $atendimentoInfo = 'Atendido por ' . $nomeLabResp;
                }
            } elseif ($pedidoMeu) {
                $atendimentoInfo = 'Em atendimento com você';
            } elseif ($pedidoOutro) {
                $atendimentoInfo = 'Em atendimento com ' . $nomeLabResp;
            }
        ?>
        <div
            class="pedido-card<?= $pedidoAtrasado ? ' atrasado' : '' ?>"
            id="card-<?= (int) $p['id_pedido'] ?>"
            role="button"
            tabindex="0"
            aria-label="Ver detalhes do pedido #<?= htmlspecialchars($numFmt) ?>"
            data-resumo="<?= $resumoPreview ?>"
            data-rotulo-detalhes="Ver detalhes do pedido #<?= htmlspecialchars($numFmt) ?>"
            data-itens="<?= $itensJson ?>"
            data-foto="<?= $fotoEstud ?>"
            data-nome="<?= $nomeEstud ?>"
            data-msg="<?= $msgAluno ?>"
            data-prazo-carrinho="<?= htmlspecialchars($prazoCarrinho, ENT_QUOTES) ?>"
            data-data-carrinho="<?= htmlspecialchars($dataCarrinhoFmt, ENT_QUOTES) ?>"
            data-proposta-carrinho="<?= htmlspecialchars($propostaCarrinho, ENT_QUOTES) ?>"
        >

            <!-- Info -->
            <div class="pedido-info">
                <div class="pedido-top-row">
                    <p class="pedido-numero">Pedido #<?= htmlspecialchars($numFmt) ?></p>
                    <?php if ($totalMateriaisCard > 0): ?>
                        <span class="pedido-chip">
                            <?= $totalMateriaisCard ?> <?= $totalMateriaisCard === 1 ? 'material' : 'materiais' ?> · <?= $totalUnidadesCard ?> un.
                        </span>
                    <?php endif; ?>
                    <?php if ($temRenovacaoPendente): ?>
                        <span class="pedido-chip renovacao">Extensão solicitada</span>
                    <?php endif; ?>
                </div>

                <div class="pedido-requester-row">
                    <?php if ($fotoEstud !== ''): ?>
                        <img src="<?= $fotoEstud ?>" alt="" class="pedido-mini-avatar" onerror="this.style.display='none'">
                    <?php else: ?>
                        <span class="pedido-mini-avatar-ph" aria-hidden="true">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>
                        </span>
                    <?php endif; ?>
                    <strong class="pedido-estudante-nome"><?= htmlspecialchars($p['nome_estudante']) ?></strong>
                </div>

                <div class="pedido-meta-row">
                    <?php if ($retiradaPrevistaRaw !== '' && $dataPrevistaRaw !== ''): ?>
                        <span class="pedido-meta-item">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <?= htmlspecialchars(date('d/m/Y', strtotime($retiradaPrevistaRaw))) ?> → <?= htmlspecialchars(date('d/m/Y', strtotime($dataPrevistaRaw))) ?><?php if ($prazoDias !== null): ?> (<?= $prazoDias ?> <?= $prazoDias === 1 ? 'dia' : 'dias' ?>)<?php endif; ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($atendimentoInfo !== ''): ?>
                        <span class="pedido-meta-item">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                            <?= htmlspecialchars($atendimentoInfo) ?>
                        </span>
                    <?php endif; ?>
                    <span class="pedido-meta-item">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        Atualizado em <?= htmlspecialchars($p['data_fmt'] ?? '—') ?>
                    </span>
                </div>

                <?php if ($pedidoAtrasado): ?>
                    <p class="pedido-aviso-linha erro">
                        <?= $diasAtraso > 0
                            ? 'Devolução em atraso há ' . $diasAtraso . ' ' . ($diasAtraso === 1 ? 'dia' : 'dias')
                            : 'Devolução em atraso' ?>
                        <?php if ($dataLimiteAtraso !== null): ?>
                            (prevista para <?= htmlspecialchars($dataLimiteAtraso->format('d/m/Y')) ?>)
                        <?php endif; ?>
                        · Conta bloqueada automaticamente até a devolução
                    </p>
                <?php elseif (in_array($status, ['pendente', 'enviado'], true) && $retiradaPrevistaRaw !== '' && $retiradaPrevistaRaw < $hojeEmprestimo && !$prazoVencidoSemRetirada): ?>
                    <p class="pedido-aviso-linha alerta">Retirada solicitada já passou · aprovar ajusta retirada para <?= htmlspecialchars(date('d/m/Y', strtotime($hojeEmprestimo))) ?></p>
                <?php elseif ($prazoVencidoSemRetirada && empty($p['data_retirada_real']) && in_array($status, ['pendente', 'enviado', 'em-separacao', 'pronto-para-retirada'], true)): ?>
                    <p class="pedido-aviso-linha erro">Período solicitado já encerrado antes da retirada</p>
                <?php endif; ?>
            </div>

            <!-- Ações -->
            <div class="pedido-actions">

                <!-- Badge de status OU botão clicável "Em atraso" -->
                <?php if ($pedidoAtrasado && $mostrarOpcaoAtraso): ?>
                    <button
                        type="button"
                        class="btn-em-atraso"
                        onclick="event.stopPropagation(); abrirNotaAtraso(<?= (int) $p['id_pedido'] ?>)"
                        title="Clique para visualizar o e-mail automático de atraso enviado ao estudante"
                    >
                        <span class="atraso-dot" aria-hidden="true"></span>
                        <span>Em atraso</span>
                        <?php if ($diasAtraso > 0): ?>
                            <span class="atraso-dias-tag"><?= $diasAtraso ?>d</span>
                        <?php endif; ?>
                        <?= svgIcon('mail') ?>
                    </button>
                <?php elseif ($pedidoAtrasado): ?>
                    <span class="status-badge em-atraso">Em atraso<?= $diasAtraso > 0 ? ' · ' . $diasAtraso . 'd' : '' ?></span>
                <?php else: ?>
                    <span class="status-badge <?= htmlspecialchars($statusInfo['class']) ?>">
                        <?= htmlspecialchars($statusInfo['label']) ?>
                    </span>
                <?php endif; ?>

                <!-- Menu de 3 risquinhos -->
                <?php
                /* Define quais ações são exibidas conforme o status atual */
                $retiradaAntecipada = $retiradaPrevistaRaw !== '' && $hojeEmprestimo < $retiradaPrevistaRaw;
                $acoes = [];
                if (in_array($status, ['pendente', 'enviado'], true)) {
                    if (!$prazoVencidoSemRetirada) {
                        $acoes[] = ['action' => 'aprovar', 'label' => 'Aprovar pedido', 'type' => 'success', 'icon' => 'check'];
                    }
                    $acoes[] = [
                        'action' => 'negar',
                        'label' => $prazoVencidoSemRetirada ? 'Negar pedido com prazo vencido' : 'Negar pedido',
                        'type' => 'danger',
                        'icon' => 'x',
                        'sugestao' => $prazoVencidoSemRetirada ? 'O período solicitado para o empréstimo já encerrou antes da aprovação. Envie um novo pedido com datas atualizadas se ainda precisar dos materiais.' : '',
                    ];
                } elseif ($prazoVencidoSemRetirada && empty($p['data_retirada_real'])
                    && in_array($status, ['em-separacao', 'pronto-para-retirada'], true)) {
                    $acoes = [
                        ['action' => 'cancelar-expirado', 'label' => 'Cancelar reserva vencida', 'type' => 'danger', 'icon' => 'x'],
                    ];
                } elseif ($status === 'em-separacao') {
                    $acoes = [
                        ['action' => 'pronto-para-retirada', 'label' => 'Pronto para retirada', 'type' => 'normal', 'icon' => 'package'],
                    ];
                } elseif ($status === 'pronto-para-retirada') {
                    if ($retiradaAntecipada) {
                        $acoes = [
                            ['action' => 'aguardando-retirada', 'label' => 'Retirada em ' . date('d/m/Y', strtotime($retiradaPrevistaRaw)), 'type' => 'normal', 'icon' => 'truck'],
                        ];
                    } else {
                        $acoes = [
                            ['action' => 'em-andamento', 'label' => 'Aguardando devolução', 'type' => 'normal', 'icon' => 'truck'],
                        ];
                    }
                } elseif (in_array($status, ['em-andamento', 'em-atraso'], true)) {
                    $acoes = [
                        ['action' => 'finalizar', 'label' => 'Pedido devolvido', 'type' => 'success', 'icon' => 'check'],
                    ];
                } elseif ($status === 'renovacao-solicitada') {
                    $acoes = [
                        ['action' => 'aprovar', 'label' => 'Aprovar renovação', 'type' => 'success', 'icon' => 'check'],
                        ['action' => 'negar',   'label' => 'Negar renovação',   'type' => 'danger',  'icon' => 'x'],
                    ];
                } elseif (in_array($status, ['finalizado', 'negado', 'cancelado'], true)) {
                    $acoes = [
                        ['action' => 'arquivar_lab', 'label' => 'Arquivar pedido', 'type' => 'normal', 'icon' => 'archive'],
                    ];
                }
                ?>

                <?php if (!$pedidoEncerradoLab && !$fluxoLivre && !$pedidoPego): ?>
                    <div class="atendimento-wrap" id="atendimento-wrap-<?= (int) $p['id_pedido'] ?>">
                        <form method="POST" action="./acessar.php" style="margin:0">
                            <?= csrfCampoInput() ?>
                            <input type="hidden" name="action" value="assumir">
                            <input type="hidden" name="id_pedido" value="<?= (int) $p['id_pedido'] ?>">
                            <button type="submit" class="btn-atendimento verde" aria-label="Atender pedido">
                                <?= svgIcon('check') ?>
                                Atender pedido
                            </button>
                        </form>
                    </div>
                <?php elseif (!$pedidoEncerradoLab && $pedidoOutro): ?>
                    <span class="pedido-bloqueado">
                        Em atendimento: <?= htmlspecialchars($nomeLabResp) ?>
                    </span>
                <?php endif; ?>

                <?php if ($temRenovacaoPendente): ?>
                <button
                    type="button"
                    class="btn-extensao"
                    onclick="event.stopPropagation(); abrirRenovacaoPedido(this)"
                    data-pedido="<?= (int) $p['id_pedido'] ?>"
                    data-itens="<?= $itensJson ?>"
                    data-foto="<?= $fotoEstud ?>"
                    data-nome="<?= $nomeEstud ?>"
                    data-proposta="<?= htmlspecialchars($prazoTexto, ENT_QUOTES) ?>"
                    data-opcao="<?= htmlspecialchars($prazoRenov, ENT_QUOTES) ?>"
                    data-data="<?= htmlspecialchars($dataRenovFmt, ENT_QUOTES) ?>"
                    data-justificativa="<?= htmlspecialchars($justRenov, ENT_QUOTES) ?>"
                    aria-label="Proposta de extensão"
                    title="Proposta de extensão da data"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                    </svg>
                </button>
                <?php endif; ?>

                <?php if ($pedidoMeu || $fluxoLivre || $pedidoEncerradoLab): ?>
                <div class="menu-wrap" id="wrap-<?= (int) $p['id_pedido'] ?>">
                    <button
                        type="button"
                        class="btn-menu"
                        onclick="toggleMenu(<?= (int) $p['id_pedido'] ?>, event)"
                        aria-label="Ações do pedido"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="8" y1="6"  x2="21" y2="6"/>
                            <line x1="8" y1="12" x2="21" y2="12"/>
                            <line x1="8" y1="18" x2="21" y2="18"/>
                            <line x1="3" y1="6"  x2="3.01" y2="6"/>
                            <line x1="3" y1="12" x2="3.01" y2="12"/>
                            <line x1="3" y1="18" x2="3.01" y2="18"/>
                        </svg>
                    </button>

                    <div class="menu-dropdown" id="menu-<?= (int) $p['id_pedido'] ?>">
                        <?php if ($pedidoMeu && !$pedidoEncerradoLab): ?>
                        <form method="POST" action="./acessar.php" style="margin:0">
                            <?= csrfCampoInput() ?>
                            <input type="hidden" name="action" value="liberar">
                            <input type="hidden" name="id_pedido" value="<?= (int) $p['id_pedido'] ?>">
                            <button type="submit" class="menu-item normal">
                                <?= svgIcon('share') ?>
                                Liberar para todos
                            </button>
                        </form>
                        <?php endif; ?>

                        <?php if (!empty($acoes) && ($pedidoMeu || $fluxoLivre || $pedidoEncerradoLab)): ?>
                        <?php if ($mostrarOpcaoAtraso && $pedidoAtrasado): ?>
                            <button
                                type="button"
                                class="menu-item danger"
                                onclick="fecharMenusAbertos(); abrirNotaAtraso(<?= (int) $p['id_pedido'] ?>)"
                            >
                                <?= svgIcon('mail') ?>
                                Em atraso
                            </button>
                        <?php endif; ?>
                        <?php foreach ($acoes as $acao): ?>
                            <?php if ($acao['action'] === 'arquivar_lab'): ?>
                            <button
                                type="button"
                                class="menu-item normal"
                                onclick="arquivarPedido(this, <?= (int) $p['id_pedido'] ?>)"
                            >
                                <?= svgIcon('archive') ?>
                                <?= htmlspecialchars($acao['label']) ?>
                            </button>

                            <?php elseif ($acao['action'] === 'aguardando-retirada'): ?>
                            <button
                                type="button"
                                class="menu-item normal"
                                disabled
                                style="opacity:.6;cursor:not-allowed"
                            >
                                <?= svgIcon($acao['icon']) ?>
                                <?= htmlspecialchars($acao['label']) ?>
                            </button>

                            <?php elseif ($acao['action'] === 'finalizar'): ?>
                            <!-- Finalizar → abre pop-up de avaliação da devolução -->
                            <button
                                type="button"
                                class="menu-item <?= htmlspecialchars($acao['type']) ?>"
                                onclick="abrirModalFinalizar(<?= (int) $p['id_pedido'] ?>)"
                            >
                                <?= svgIcon($acao['icon']) ?>
                                <?= htmlspecialchars($acao['label']) ?>
                            </button>

                            <?php elseif ($acao['action'] === 'negar'): ?>
                            <!-- Negar → abre modal com justificativa -->
                            <button
                                type="button"
                                class="menu-item danger"
                                data-sugestao="<?= htmlspecialchars($acao['sugestao'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                onclick="abrirModalNegar(<?= (int) $p['id_pedido'] ?>, this.dataset.sugestao)"
                            >
                                <?= svgIcon($acao['icon']) ?>
                                <?= htmlspecialchars($acao['label']) ?>
                            </button>

                            <?php else: ?>
                            <!-- Outras ações → POST direto -->
                            <form method="POST" action="./acessar.php" style="margin:0">
                                <?= csrfCampoInput() ?>
                                <input type="hidden" name="action"    value="<?= htmlspecialchars($acao['action']) ?>">
                                <input type="hidden" name="id_pedido" value="<?= (int) $p['id_pedido'] ?>">
                                <button
                                    type="submit"
                                    class="menu-item <?= htmlspecialchars($acao['type']) ?>"
                                >
                                    <?= svgIcon($acao['icon']) ?>
                                    <?= htmlspecialchars($acao['label']) ?>
                                </button>
                            </form>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

            </div>
        </div>
        <?php if ($temPilha && $indicePedido === 0): ?>
                </div>
                <div class="pedido-grupo-revelar" id="pedidos-aluno-<?= $idEstudante ?>">
                    <div class="pedido-grupo-janela">
                        <div class="pedido-grupo-outros">
        <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($temPilha): ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</main>

<?php
/* Helper: retorna SVG inline por nome de ícone */
function svgIcon(string $name): string {
    $icons = [
        'check'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>',
        'x'       => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
        'eye'     => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>',
        'share'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/></svg>',
        'package' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="16.5" y1="9.4" x2="7.5" y2="4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>',
        'truck'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>',
        'archive' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>',
        'mail'    => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>',
    ];
    return $icons[$name] ?? '';
}
?>

<script src="../assets/js/pedido-calendario-preview.js?v=2"></script>
<script>
    /* ── User dropdown ───────────────────── */
    function toggleUserDropdown() {
        document.getElementById('navUser').classList.toggle('open');
    }

    document.addEventListener('click', function (e) {
        const navUser = document.getElementById('navUser');
        if (navUser && !navUser.contains(e.target)) navUser.classList.remove('open');
    });

    /* ── Menus de 3 risquinhos (com z-index elevado e abertura para cima se perto do fim da tela) ── */
    let menuAberto = null;

    function fecharMenusAbertos() {
        document.querySelectorAll('.menu-dropdown.open').forEach(function (el) {
            el.classList.remove('open', 'open-up');
        });
        document.querySelectorAll('.pedido-card.menu-aberto').forEach(function (c) {
            c.classList.remove('menu-aberto');
        });
        menuAberto = null;
    }

    function toggleMenu(id, e) {
        e.stopPropagation();
        const menu = document.getElementById('menu-' + id);
        if (!menu) return;

        const jaAberto = menu.classList.contains('open');
        fecharMenusAbertos();
        if (jaAberto) return;

        const card = menu.closest('.pedido-card');
        if (card) card.classList.add('menu-aberto');

        menu.classList.add('open');
        const btnRect = menu.parentElement ? menu.parentElement.getBoundingClientRect() : null;
        const menuHeight = menu.offsetHeight || 160;
        if (btnRect && (btnRect.bottom + menuHeight + 16 > window.innerHeight) && (btnRect.top > menuHeight + 16)) {
            menu.classList.add('open-up');
        }
        menuAberto = menu;
    }

    /* Clique fora fecha o menu */
    document.addEventListener('click', function () {
        fecharMenusAbertos();
    });

    /* ── Modal de negação ────────────────── */
    function abrirModalNegar(id_pedido, sugestao = '') {
        fecharMenusAbertos();

        document.getElementById('modalNegarId').value = id_pedido;
        const inputJust = document.getElementById('justificativaInput');
        inputJust.value = (sugestao || '').slice(0, 300);
        const contJust = document.getElementById('justificativaContador');
        if (contJust) contJust.textContent = inputJust.value.length + '/300';
        document.getElementById('modalHint').textContent = 'Obrigatório para prosseguir.';
        document.getElementById('modalHint').classList.remove('error');
        document.getElementById('modalNegar').classList.add('open');
        setTimeout(function () { inputJust.focus(); }, 100);
    }

    document.getElementById('justificativaInput')?.addEventListener('input', function () {
        const contJust = document.getElementById('justificativaContador');
        if (contJust) contJust.textContent = this.value.length + '/300';
    });

    function fecharModalNegar() {
        document.getElementById('modalNegar').classList.remove('open');
    }

    /* Fecha modal ao clicar no overlay */
    document.getElementById('modalNegar').addEventListener('click', function (e) {
        if (e.target === this) fecharModalNegar();
    });

    /* Fecha modais com Escape */
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            fecharModalNegar();
            fecharPreview();
            fecharNotaAtraso();
            fecharModalFinalizar();
        }
    });

    /* Validação client-side antes de submeter */
    document.getElementById('formNegar').addEventListener('submit', function (e) {
        const val = document.getElementById('justificativaInput').value.trim();
        if (val === '') {
            e.preventDefault();
            const hint = document.getElementById('modalHint');
            hint.textContent = 'Por favor, preencha a justificativa antes de confirmar.';
            hint.classList.add('error');
            document.getElementById('justificativaInput').focus();
        }
    });

    /* ── Arquivar pedido (AJAX) ──────────── */
    async function arquivarPedido(btn, id) {
        btn.disabled = true;
        fecharMenusAbertos();

        const fd = new FormData();
        fd.append('id', id);
        fd.append('acao', 'arquivar');

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res  = await fetch('../api/pedido_arquivar_lab.php', {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
                body: fd,
            });
            const data = await res.json();

            if (!data.ok) { btn.disabled = false; return; }

            const card = document.getElementById('card-' + id);
            if (card) {
                const grupo = card.closest('.pedido-grupo');
                card.classList.add('arquivando');
                await Promise.allSettled(card.getAnimations().map(animacao => animacao.finished));
                card.remove();
                if (grupo) atualizarGrupoPedidos(grupo)?.focus();
                const lista = document.querySelector('.pedidos-list');
                const total = lista.querySelectorAll('.pedido-card').length;
                document.getElementById('pedidosTotal').textContent = total + (total === 1 ? ' pedido' : ' pedidos');
                if (total === 0) {
                    const aviso = document.createElement('p');
                    aviso.className = 'empty-state';
                    aviso.textContent = 'Nenhum pedido encontrado.';
                    lista.append(aviso);
                }
            }
        } catch (_) {
            btn.disabled = false;
        }
    }

    /* ── Modal preview de pedido (3 chaves: Geral | Descrição | Agenda) ── */
    let previewTrigger = null;
    let previewAbaAtual = 'geral';

    function atualizarThumbPreview(instant) {
        const tabs = document.getElementById('previewTabs');
        const thumb = document.getElementById('previewTabThumb');
        if (!tabs || !thumb) return;
        const ativo = tabs.querySelector('.preview-tab[aria-selected="true"]');
        if (!ativo) {
            thumb.classList.remove('is-visible');
            return;
        }
        const rectC = tabs.getBoundingClientRect();
        const rectA = ativo.getBoundingClientRect();
        if (rectA.width <= 0) return;

        if (instant) {
            thumb.classList.add('is-instant');
        } else {
            thumb.classList.remove('is-instant');
        }
        thumb.style.width = rectA.width + 'px';
        thumb.style.transform = 'translateX(' + (rectA.left - rectC.left) + 'px)';
        thumb.classList.add('is-visible');
        if (instant) {
            void thumb.offsetWidth;
            thumb.classList.remove('is-instant');
        }
    }

    function selecionarAbaPreview(aba, instant) {
        const mapa = {
            geral: { btn: 'tabBtnGeral', panel: 'tabPanelGeral' },
            descricao: { btn: 'tabBtnDescricao', panel: 'tabPanelDescricao' },
            agenda: { btn: 'tabBtnAgenda', panel: 'tabPanelAgenda' },
        };
        if (!mapa[aba]) aba = 'geral';
        previewAbaAtual = aba;

        Object.entries(mapa).forEach(function ([chave, ids]) {
            const ativo = chave === aba;
            const btnEl = document.getElementById(ids.btn);
            const panelEl = document.getElementById(ids.panel);
            if (btnEl) {
                btnEl.setAttribute('aria-selected', ativo ? 'true' : 'false');
                btnEl.setAttribute('tabindex', ativo ? '0' : '-1');
            }
            if (panelEl) {
                panelEl.hidden = !ativo;
            }
        });

        const bodyEl = document.getElementById('previewBodyScroll');
        if (bodyEl) bodyEl.scrollTop = 0;

        atualizarThumbPreview(Boolean(instant));
    }

    document.querySelectorAll('#previewTabs .preview-tab').forEach(function (tabBtn) {
        tabBtn.addEventListener('click', function () {
            selecionarAbaPreview(tabBtn.getAttribute('data-tab') || 'geral', false);
        });
        tabBtn.addEventListener('keydown', function (e) {
            const ordem = ['geral', 'descricao', 'agenda'];
            const idx = ordem.indexOf(previewAbaAtual);
            if (e.key === 'ArrowRight') {
                e.preventDefault();
                const prox = ordem[(idx + 1) % ordem.length];
                selecionarAbaPreview(prox, false);
                document.querySelector(`#previewTabs [data-tab="${prox}"]`)?.focus();
            } else if (e.key === 'ArrowLeft') {
                e.preventDefault();
                const ant = ordem[(idx - 1 + ordem.length) % ordem.length];
                selecionarAbaPreview(ant, false);
                document.querySelector(`#previewTabs [data-tab="${ant}"]`)?.focus();
            }
        });
    });

    window.addEventListener('resize', function () {
        const modal = document.getElementById('modalPreview');
        if (modal && modal.classList.contains('open')) {
            atualizarThumbPreview(true);
        }
    });

    function textoRodapeNotaFiscal(resumo) {
        if (resumo.atrasado) {
            return 'Devolução em atraso: a conta do estudante está bloqueada automaticamente para novos pedidos e será desbloqueada assim que o material retornar ao laboratório.';
        }
        switch (String(resumo.status_raw || '')) {
            case 'pendente':
            case 'enviado':
                return 'Pedido aguardando análise e aprovação da equipe do laboratório antes da separação.';
            case 'em-separacao':
                return 'Pedido aprovado e reservado no estoque. Separe os materiais e marque como pronto para retirada.';
            case 'pronto-para-retirada':
                return 'Materiais separados e disponíveis no balcão do laboratório aguardando retirada pelo estudante.';
            case 'em-andamento':
                return 'Empréstimo retirado e em andamento. Confira os materiais ao registrar a devolução.';
            case 'renovacao-solicitada':
                return 'O estudante solicitou extensão de prazo. Avalie a proposta de renovação para aprovar ou negar.';
            case 'finalizado':
                return 'Devolução registrada e concluída. Use o botão "i" ao lado do status para consultar a avaliação dos itens.';
            case 'negado':
                return 'Solicitação negada pelo laboratório. A justificativa foi enviada ao estudante.';
            case 'cancelado':
                return 'Reserva cancelada com liberação automática das unidades no estoque.';
            default:
                return 'Registro operacional do Laboratório de Hardware · IFFar Campus Frederico Westphalen.';
        }
    }

    function abrirPreview(btn) {
        const itens = JSON.parse(btn.getAttribute('data-itens') || '[]');
        const resumo = JSON.parse(btn.getAttribute('data-resumo') || '{}');
        const foto = btn.getAttribute('data-foto') || '';
        const nome = btn.getAttribute('data-nome') || 'Sem nome';
        const msgAluno = (btn.getAttribute('data-msg') || '').trim();
        const prazoCarrinho = (btn.getAttribute('data-prazo-carrinho') || '').trim();
        const dataCarrinho = (btn.getAttribute('data-data-carrinho') || '').trim();
        const propostaCarrinho = (btn.getAttribute('data-proposta-carrinho') || '').trim();

        const numLabel = resumo.numero ? `#${resumo.numero}` : `#${resumo.id_pedido || '000'}`;
        document.getElementById('previewTitulo').textContent = `Pedido ${numLabel}`;
        const statusEl = document.getElementById('previewStatus');
        statusEl.textContent = resumo.status || 'Não informado';
        statusEl.className = 'status-badge ' + (resumo.status_classe || 'pendente');
        document.getElementById('previewNome').textContent = nome;
        document.getElementById('previewFoto').innerHTML = foto
            ? `<img src="${escapeHtml(foto)}" alt="" class="preview-avatar">`
            : '<div class="preview-avatar-placeholder" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg></div>';

        const cadastro = [
            resumo.matricula ? `Matrícula: ${resumo.matricula}` : '',
            resumo.turma ? `Turma: ${resumo.turma}` : '',
            resumo.email ? resumo.email : '',
        ].filter(Boolean);
        document.getElementById('previewCadastro').textContent = cadastro.join(' · ');
        document.getElementById('previewCadastro').hidden = cadastro.length === 0;

        /* ── Alerta de atraso no topo da aba Geral ── */
        const atrasoAlert = document.getElementById('previewAtrasoAlert');
        const atrasoTexto = document.getElementById('previewAtrasoTexto');
        const atrasoBtn = document.getElementById('previewAtrasoBtn');
        const notaFiscalEl = document.getElementById('previewNotaFiscal');
        if (notaFiscalEl) notaFiscalEl.classList.toggle('is-atrasado', Boolean(resumo.atrasado));

        if (resumo.atrasado) {
            const diasAt = Number(resumo.dias_atraso || 0);
            atrasoTexto.textContent = diasAt > 0
                ? `Em atraso há ${diasAt} ${diasAt === 1 ? 'dia' : 'dias'}. Conta bloqueada automaticamente até a devolução.`
                : 'Devolução em atraso. Conta bloqueada automaticamente até a devolução.';
            atrasoAlert.hidden = false;
            if (resumo.pode_ver_nota_atraso && Number(resumo.id_pedido) > 0) {
                atrasoBtn.hidden = false;
                atrasoBtn.onclick = function () {
                    const pid = Number(resumo.id_pedido);
                    fecharPreview();
                    abrirNotaAtraso(pid);
                };
            } else {
                atrasoBtn.hidden = true;
                atrasoBtn.onclick = null;
            }
        } else {
            atrasoAlert.hidden = true;
            atrasoBtn.hidden = true;
            atrasoBtn.onclick = null;
        }

        /* ── Avaliação de devolução (botão "i" se finalizado) ── */
        const calApi = window.CircuitoPedidoCalendario;
        if (calApi && typeof calApi.configurarInfoFinalizado === 'function') {
            calApi.configurarInfoFinalizado(
                document.getElementById('previewInfoFinalizadoBtn'),
                document.getElementById('previewInfoFinalizadoBox'),
                {
                    statusRaw: resumo.status_raw || '',
                    itens: itens,
                    avaliacao: resumo.avaliacao_devolucao || null,
                }
            );
        }

        /* ── CHAVE 1: GERAL (Nota Fiscal adaptada ao laboratorista) ── */
        const prazoInfo = (resumo.prazo_dias != null && Number(resumo.prazo_dias) > 0)
            ? { dias: Number(resumo.prazo_dias), mesmoDia: Boolean(resumo.prazo_mesmo_dia) }
            : (calApi ? calApi.calcularPrazoDias(resumo.periodo_inicio, resumo.periodo_fim) : null);
        const prazoExibicao = calApi
            ? calApi.formatarPrazoDias(prazoInfo, prazoCarrinho)
            : (prazoCarrinho || 'Não informado');

        document.getElementById('nfLabCodigo').textContent = `Pedido ${numLabel}`;
        document.getElementById('nfLabSolicitante').textContent = nome;
        document.getElementById('nfLabResponsavel').textContent = resumo.responsavel || 'Aguardando atendimento';
        document.getElementById('nfLabCriacao').textContent = formatDateBr(resumo.data_criacao) || 'Não informada';
        document.getElementById('nfLabAtualizacao').textContent = formatDateBr(resumo.data_atualizacao) || formatDateBr(resumo.data_criacao) || '—';

        const retPrevFmt = formatDateBr(resumo.data_retirada_prevista);
        document.getElementById('nfLabRetiradaPrev').textContent = retPrevFmt || formatDateBr(resumo.data_criacao) || 'A definir';
        document.getElementById('nfLabDevolucaoPrev').textContent = formatDateBr(resumo.data_devolucao_prevista) || 'A definir';

        const extrasDatas = [
            ['nfLabRetiradaReal', resumo.data_retirada_real],
            ['nfLabDevolucaoReal', resumo.data_devolucao_real],
            ['nfLabDataProposta', formatDateBr(dataCarrinho) !== formatDateBr(resumo.data_devolucao_prevista) ? dataCarrinho : ''],
        ];
        extrasDatas.forEach(function ([idCampo, rawVal]) {
            const fmt = formatDateBr(rawVal);
            document.getElementById(idCampo).textContent = fmt;
            document.getElementById(idCampo + 'Wrap').hidden = fmt === '';
        });

        document.getElementById('nfLabDuracao').textContent = prazoExibicao;
        document.getElementById('nfLabAlertaLongo').hidden = !(prazoInfo && Number(prazoInfo.dias) > 14);
        const nfAtrasoPill = document.getElementById('nfLabAlertaAtraso');
        if (resumo.atrasado) {
            const diasAt = Number(resumo.dias_atraso || 0);
            nfAtrasoPill.textContent = diasAt > 0
                ? `${diasAt} ${diasAt === 1 ? 'dia' : 'dias'} em atraso`
                : 'Em atraso';
            nfAtrasoPill.hidden = false;
        } else {
            nfAtrasoPill.hidden = true;
        }

        const totalUnidades = itens.reduce(function (acc, it) {
            return acc + Math.max(1, Number(it.qtd_aprovada != null ? it.qtd_aprovada : it.qtd_solicitada) || 1);
        }, 0);
        document.getElementById('nfLabItensResumo').textContent = `${itens.length} ${itens.length === 1 ? 'item' : 'itens'} · ${totalUnidades} un.`;
        document.getElementById('previewTabItensBadge').textContent = String(itens.length);

        const nfItensLista = document.getElementById('nfLabItensLista');
        if (itens.length > 0) {
            nfItensLista.innerHTML = itens.map(function (it) {
                const qtd = Math.max(1, Number(it.qtd_aprovada != null ? it.qtd_aprovada : it.qtd_solicitada) || 1);
                return `<li><span class="nf-lab-item-nome">${escapeHtml(it.nome_comp)}</span><span class="nf-lab-item-qtd">${qtd}x</span></li>`;
            }).join('');
        } else {
            nfItensLista.innerHTML = '<li><span class="nf-lab-item-nome" style="color:var(--texto-auxiliar)">Nenhum item registrado</span></li>';
        }
        document.getElementById('nfLabRodape').textContent = textoRodapeNotaFiscal(resumo);

        /* ── CHAVE 2: DESCRIÇÃO (Itens solicitados + Motivo) ── */
        let itensHtml = '';
        if (itens.length > 0) {
            itensHtml = itens.map(item => {
                const imgHtml = item.imagem_url
                    ? `<img src="${escapeHtml(item.imagem_url)}" alt="${escapeHtml(item.nome_comp)}" class="preview-item-img">`
                    : '<div class="preview-item-placeholder">📦</div>';
                return `
                    <a href="./catalogo.php?id=${encodeURIComponent(item.id_comp)}" class="preview-item">
                        ${imgHtml}
                        <div class="preview-item-info">
                            <p class="preview-item-nome">${escapeHtml(item.nome_comp)}</p>
                            <p class="preview-item-qtd">Quantidade solicitada: ${escapeHtml(String(item.qtd_solicitada))}${item.qtd_aprovada != null ? ` · Aprovada: ${escapeHtml(String(item.qtd_aprovada))}` : ''}</p>
                        </div>
                    </a>
                `;
            }).join('');
        } else {
            itensHtml = '<p class="preview-empty">Nenhum item solicitado.</p>';
        }

        document.getElementById('previewItems').innerHTML = itensHtml;
        document.getElementById('previewItensTotal').textContent = `${itens.length} ${itens.length === 1 ? 'material' : 'materiais'} · ${totalUnidades} un.`;

        const temPrazoEstruturado = prazoCarrinho !== '' || dataCarrinho !== '' || propostaCarrinho !== '';
        const motivoFinal = propostaCarrinho !== ''
            ? propostaCarrinho
            : (!temPrazoEstruturado && msgAluno !== '' ? msgAluno : '');
        const justEl = document.getElementById('previewJustificativa');
        if (motivoFinal !== '') {
            justEl.textContent = motivoFinal;
            justEl.classList.remove('preview-msg-empty');
        } else {
            justEl.textContent = 'Nenhum motivo informado pelo estudante.';
            justEl.classList.add('preview-msg-empty');
        }

        const motivoNeg = String(resumo.motivo_negacao || '').trim();
        document.getElementById('previewNegacaoWrap').hidden = motivoNeg === '';
        document.getElementById('previewNegacaoTexto').textContent = motivoNeg;

        const mostrarObsExtra = !temPrazoEstruturado && msgAluno !== '' && msgAluno !== motivoFinal;
        document.getElementById('previewMsgWrap').hidden = !mostrarObsExtra;
        document.getElementById('previewMensagemAluno').textContent = msgAluno;

        /* ── CHAVE 3: AGENDA (Apenas o calendário do período solicitado) ── */
        const calSection = document.getElementById('previewCalendarioSection');
        const calVazio = document.getElementById('previewCalendarioVazio');
        const calContainer = document.getElementById('previewCalendario');
        const calDiasPill = document.getElementById('previewCalendarioDias');
        if (calApi && resumo.periodo_inicio && resumo.periodo_fim) {
            const calRes = calApi.renderizarCalendarioPedido(calContainer, {
                inicioIso: resumo.periodo_inicio,
                fimIso: resumo.periodo_fim,
                inicioLabel: resumo.periodo_inicio_label || 'Retirada prevista',
                fimLabel: 'Devolução prevista',
                hojeIso: resumo.hoje || '',
                atrasado: Boolean(resumo.atrasado),
                diasAtraso: Number(resumo.dias_atraso || 0),
            });
            calSection.hidden = !calRes.ok;
            calVazio.hidden = calRes.ok;
            calDiasPill.textContent = calRes.ok ? calRes.prazoTexto : '';
        } else {
            calSection.hidden = true;
            calVazio.hidden = false;
            calContainer.innerHTML = '';
            calDiasPill.textContent = '';
        }

        previewTrigger = btn;
        const modal = document.getElementById('modalPreview');
        modal.classList.add('open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('preview-pedido-aberto');
        selecionarAbaPreview('geral', true);
        requestAnimationFrame(function () {
            atualizarThumbPreview(true);
        });
        document.getElementById('tabBtnGeral').focus();
    }

    function fecharPreview() {
        const modal = document.getElementById('modalPreview');
        if (!modal.classList.contains('open')) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('preview-pedido-aberto');
        if (previewTrigger) previewTrigger.focus();
    }

    function definirGrupoAberto(grupo, aberto) {
        const botao = grupo.querySelector('.pedido-grupo-toggle');
        const restantes = grupo.querySelector('.pedido-grupo-revelar');
        const capa = grupo.querySelector('.pedido-grupo-capa > .pedido-card');
        const total = grupo.querySelector('.pedido-grupo-total').textContent;
        const nome = grupo.dataset.aluno;
        grupo.dataset.aberto = String(aberto);
        restantes.inert = !aberto;
        botao.setAttribute('aria-expanded', String(aberto));
        botao.setAttribute('aria-label', (aberto ? 'Recolher ' : 'Expandir ') + total + ' de ' + nome);
        capa.setAttribute('aria-label', aberto ? capa.dataset.rotuloDetalhes : 'Expandir ' + total + ' de ' + nome);
    }

    function atualizarGrupoPedidos(grupo) {
        const capa = grupo.querySelector('.pedido-grupo-capa');
        const outros = grupo.querySelector('.pedido-grupo-outros');
        if (!capa.firstElementChild && outros.firstElementChild) {
            capa.append(outros.firstElementChild);
        }
        const pedidoPrincipal = capa.firstElementChild;
        if (!pedidoPrincipal) {
            grupo.remove();
            return null;
        }
        const quantidade = 1 + outros.childElementCount;
        if (quantidade === 1) {
            pedidoPrincipal.setAttribute('aria-label', pedidoPrincipal.dataset.rotuloDetalhes);
            grupo.replaceWith(pedidoPrincipal);
            return pedidoPrincipal;
        }
        grupo.dataset.camadas = String(Math.min(2, outros.childElementCount));
        grupo.querySelector('.pedido-grupo-total').textContent = quantidade + ' pedidos';
        grupo.querySelector('.pedido-grupo-controle').hidden = false;
        definirGrupoAberto(grupo, grupo.dataset.aberto === 'true');
        return grupo.querySelector('.pedido-grupo-toggle');
    }

    function alternarGrupoPedidos(grupo, aberto) {
        fecharMenusAbertos();
        grupo.dataset.interagiu = '';
        definirGrupoAberto(grupo, aberto);
    }

    document.querySelectorAll('.pedido-grupo').forEach(grupo => {
        const botao = atualizarGrupoPedidos(grupo);
        botao?.addEventListener('click', () => alternarGrupoPedidos(grupo, grupo.dataset.aberto !== 'true'));
    });

    function ativarCardPedido(card) {
        const grupo = card.closest('.pedido-grupo');
        if (grupo?.dataset.aberto === 'false' && card.parentElement.classList.contains('pedido-grupo-capa')) {
            alternarGrupoPedidos(grupo, true);
            return;
        }
        abrirPreview(card);
    }

    document.querySelectorAll('.pedido-card[data-resumo]').forEach(function (card) {
        card.addEventListener('click', function (e) {
            if (e.target.closest('button, a, form, input, select, textarea, .menu-wrap, .atendimento-wrap, .btn-em-atraso')) {
                return;
            }
            ativarCardPedido(card);
        });
        card.addEventListener('keydown', function (e) {
            if (e.target !== card) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                ativarCardPedido(card);
            }
        });
    });
    <?php if ($pedidoAlvo > 0): ?>
    const cardDaNotificacao = document.getElementById('card-<?= $pedidoAlvo ?>');
    if (cardDaNotificacao) abrirPreview(cardDaNotificacao);
    <?php endif; ?>

    document.getElementById('modalPreview').addEventListener('keydown', function (e) {
        if (e.key !== 'Tab') return;
        const controles = Array.from(this.querySelectorAll('a[href], button')).filter(function (el) {
            return !el.disabled && el.offsetParent !== null;
        });
        if (!controles.length) return;
        const primeiro = controles[0];
        const ultimo = controles[controles.length - 1];
        if (e.shiftKey && document.activeElement === primeiro) {
            e.preventDefault();
            ultimo.focus();
        } else if (!e.shiftKey && document.activeElement === ultimo) {
            e.preventDefault();
            primeiro.focus();
        }
    });

    function abrirRenovacaoPedido(btn) {
        const idPedido = Number(btn.getAttribute('data-pedido') || '0');
        const itens = JSON.parse(btn.getAttribute('data-itens') || '[]');
        const foto = btn.getAttribute('data-foto') || '';
        const nome = btn.getAttribute('data-nome') || 'Aluno';
        const opcaoPrazo = (btn.getAttribute('data-opcao') || '').trim();
        const proposta = (btn.getAttribute('data-proposta') || '').trim();
        const dataSug = (btn.getAttribute('data-data') || '').trim();
        const justificativa = (btn.getAttribute('data-justificativa') || '').trim();

        const headerHtml = foto
            ? `<img src="${foto}" alt="${nome}" class="preview-avatar">`
            : '<div class="preview-avatar-placeholder">👤</div>';

        document.getElementById('renovHeader').innerHTML =
            headerHtml + `<p class="preview-nome">${escapeHtml(nome)}</p>`;

        let itensHtml = '';
        if (itens.length > 0) {
            itensHtml = itens.map(item => {
                const imgHtml = item.imagem_url
                    ? `<img src="${escapeHtml(item.imagem_url)}" alt="${escapeHtml(item.nome_comp)}" class="preview-item-img">`
                    : '<div class="preview-item-placeholder">📦</div>';
                return `
                    <div class="preview-item">
                        ${imgHtml}
                        <div class="preview-item-info">
                            <p class="preview-item-nome">${escapeHtml(item.nome_comp)}</p>
                            <p class="preview-item-qtd">Quantidade: ${item.qtd_solicitada}</p>
                        </div>
                    </div>
                `;
            }).join('');
        } else {
            itensHtml = '<p class="preview-empty">Nenhum item solicitado.</p>';
        }
        document.getElementById('renovItems').innerHTML = itensHtml;

        document.getElementById('renovConcordarId').value = idPedido > 0 ? String(idPedido) : '';
        document.getElementById('renovDiscordarId').value = idPedido > 0 ? String(idPedido) : '';

        const intervencao = `O aluno, ${nome} está querendo ${proposta}.`;
        document.getElementById('renovIntervencao').innerHTML = escapeHtml(intervencao);

        const dataSeteMais = document.getElementById('renovDataSeteMais');
        if (opcaoPrazo === '7+' && dataSug !== '') {
            const dataBr = formatDateBr(dataSug);
            dataSeteMais.style.display = 'block';
            dataSeteMais.textContent = `DATA QUE O ALUNO QUER: ${dataBr}`;
        } else {
            dataSeteMais.style.display = 'none';
            dataSeteMais.textContent = '';
        }

        const textoProposta = justificativa !== ''
            ? `Segue a proposta do aluno ${nome}, para aumento da data: ${justificativa}`
            : `Segue a proposta do aluno ${nome}, para aumento da data: sem justificativa informada.`;
        document.getElementById('renovProposta').innerHTML = escapeHtml(textoProposta);

        document.getElementById('modalRenovacaoPedido').classList.add('open');
    }

    function fecharRenovacaoPedido() {
        document.getElementById('modalRenovacaoPedido').classList.remove('open');
    }

    let pedidoNotaAtual = null;

    function renderizarModalAtraso(data) {
        const chat = document.getElementById('notaChat');
        const header = document.getElementById('notaHeader');
        const erro = document.getElementById('notaErro');
        const emailManualBtn = document.getElementById('notaEmailManualBtn');

        const aluno = data.aluno || {};
        const foto = aluno.foto || '';
        const nome = aluno.nome || 'Estudante';
        const primeiroNome = aluno.primeiro_nome || nome.split(/\s+/)[0] || 'Estudante';
        const email = (aluno.email || '').trim();
        const numeroPedido = String(data.numero_pedido || data.id_pedido || '000');
        const atrasoDias = Number(data.dias_atraso || 0);
        const dataDev = data.data_devolucao || 'Não informada';
        const itens = Array.isArray(data.itens) ? data.itens : [];
        const infoEmail = data.email || {};

        const tempoLabel = atrasoDias > 0
            ? `${atrasoDias} ${atrasoDias === 1 ? 'dia' : 'dias'} de atraso`
            : 'Devolução em atraso';

        header.innerHTML = `
            <div class="nota-header-left">
                ${foto ? `<img src="${escapeHtml(foto)}" alt="" class="nota-avatar" onerror="this.outerHTML='<div class=&quot;nota-avatar-placeholder&quot; aria-hidden=&quot;true&quot;>👤</div>'">` : '<div class="nota-avatar-placeholder" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg></div>'}
                <div class="nota-header-text">
                    <p class="nota-nome">${escapeHtml(nome)}</p>
                    <p class="nota-prazo">
                        <span class="atraso-dot" aria-hidden="true"></span>
                        <span>Pedido #${escapeHtml(numeroPedido)} · ${escapeHtml(tempoLabel)}</span>
                    </p>
                </div>
            </div>
            <button type="button" class="preview-x-btn" onclick="fecharNotaAtraso()" aria-label="Fechar">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        `;

        /* Barra de status da entrega automática do e-mail */
        let statusBarHtml = '';
        if (infoEmail.status === 'enviado') {
            const quando = infoEmail.enviado_em ? ` em ${escapeHtml(infoEmail.enviado_em)}` : '';
            statusBarHtml = `
                <div class="atraso-status-bar ok">
                    <div class="atraso-status-info">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                        <div>
                            <strong>E-mail automático enviado${quando}</strong>
                            <span>Destinatário: ${escapeHtml(infoEmail.destino || email)} · Conta bloqueada até a devolução.</span>
                        </div>
                    </div>
                </div>
            `;
        } else if (infoEmail.status === 'sem_email') {
            statusBarHtml = `
                <div class="atraso-status-bar warn">
                    <div class="atraso-status-info">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <div>
                            <strong>Notificação interna enviada · Estudante sem e-mail cadastrado</strong>
                            <span>O bloqueio automático para novos pedidos já está ativo no sistema até a devolução.</span>
                        </div>
                    </div>
                </div>
            `;
        } else {
            const erroDetalhe = infoEmail.erro || 'O disparo automático do e-mail ainda não pôde ser concluído.';
            statusBarHtml = `
                <div class="atraso-status-bar err">
                    <div class="atraso-status-info">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <div>
                            <strong>Notificação interna enviada · E-mail pendente</strong>
                            <span>${escapeHtml(erroDetalhe)}</span>
                        </div>
                    </div>
                    <button type="button" class="btn-reenviar-email" onclick="reenviarEmailAtraso(${Number(data.id_pedido || pedidoNotaAtual)}, this)">Reenviar e-mail</button>
                </div>
            `;
        }

        const itensListaHtml = itens.length > 0
            ? `<div class="atraso-email-itens">
                   <p class="atraso-email-itens-titulo">Materiais vinculados</p>
                   <ul>${itens.map(it => `<li>&bull; ${escapeHtml(it.nome)} <strong>(${Number(it.qtd || 1)} un.)</strong></li>`).join('')}</ul>
               </div>`
            : '';

        const assuntoExib = infoEmail.assunto || `C.I.R.C.U.I.T.O.: Aviso de devolução em atraso (Pedido #${numeroPedido})`;
        const destinoExib = infoEmail.destino || email || 'Não cadastrado';

        chat.innerHTML = `
            ${statusBarHtml}
            <article class="atraso-email-card" aria-label="Prévia do e-mail automático enviado">
                <div class="atraso-email-meta">
                    <div class="atraso-email-meta-row"><span>Assunto:</span><strong>${escapeHtml(assuntoExib)}</strong></div>
                    <div class="atraso-email-meta-row"><span>Para:</span><strong>${escapeHtml(destinoExib)}</strong></div>
                    <div class="atraso-email-meta-row"><span>Envio:</span><strong>C.I.R.C.U.I.T.O. · Comunicado automático</strong></div>
                </div>
                <div class="atraso-email-body">
                    <p>Olá, <strong>${escapeHtml(primeiroNome)}</strong>,</p>
                    <p>Informamos que o prazo previsto para devolução dos materiais do <strong>Pedido #${escapeHtml(numeroPedido)}</strong> no Laboratório de Hardware (IFFar · Campus Frederico Westphalen) foi ultrapassado.</p>
                    <div class="atraso-email-grid">
                        <div class="atraso-email-kv"><span>Pedido</span><strong>#${escapeHtml(numeroPedido)}</strong></div>
                        <div class="atraso-email-kv"><span>Devolução prevista</span><strong>${escapeHtml(dataDev)}</strong></div>
                        <div class="atraso-email-kv"><span>Tempo em atraso</span><strong class="erro">${escapeHtml(atrasoDias > 0 ? `${atrasoDias} ${atrasoDias === 1 ? 'dia' : 'dias'}` : 'Prazo vencido')}</strong></div>
                        <div class="atraso-email-kv"><span>Situação da conta</span><strong class="erro">Bloqueada p/ novos pedidos</strong></div>
                    </div>
                    ${itensListaHtml}
                    <div class="atraso-email-callout">
                        <strong>Bloqueio automático ativo até a devolução</strong>
                        Enquanto este empréstimo permanecer pendente, sua conta no C.I.R.C.U.I.T.O. permanecerá bloqueada para novas solicitações. O desbloqueio será realizado automaticamente assim que os materiais forem devolvidos e conferidos no laboratório.
                    </div>
                    <p style="color:var(--texto-secundario);font-size:0.81rem;">Solicitamos que compareça ao Laboratório de Hardware o mais breve possível para regularizar a entrega. Caso já tenha devolvido os materiais ou precise de orientações, procure a equipe do laboratório.</p>
                </div>
            </article>
        `;

        if (email !== '') {
            const assuntoManual = encodeURIComponent(`Devolução pendente: Pedido #${numeroPedido} (C.I.R.C.U.I.T.O.)`);
            emailManualBtn.href = `mailto:${encodeURIComponent(email)}?subject=${assuntoManual}`;
            emailManualBtn.hidden = false;
        } else {
            emailManualBtn.hidden = true;
            emailManualBtn.href = '#';
        }
        erro.textContent = '';
    }

    async function abrirNotaAtraso(idPedido) {
        pedidoNotaAtual = idPedido;

        const modal = document.getElementById('modalNotaAtraso');
        const chat = document.getElementById('notaChat');
        const header = document.getElementById('notaHeader');
        const erro = document.getElementById('notaErro');
        const emailManualBtn = document.getElementById('notaEmailManualBtn');

        chat.innerHTML = '<p class="nota-empty">Carregando comunicado automático...</p>';
        header.innerHTML = '';
        erro.textContent = '';
        emailManualBtn.hidden = true;
        modal.classList.add('open');
        document.body.classList.add('preview-pedido-aberto');

        try {
            const params = new URLSearchParams({ acao: 'buscar', id_pedido: String(idPedido) });
            const res = await fetch('../api/pedido_atraso_nota.php?' + params.toString());
            const data = await res.json();

            if (!data.ok) {
                erro.textContent = data.erro || 'Não foi possível carregar o comunicado de atraso.';
                chat.innerHTML = '<p class="nota-empty">Não foi possível carregar os dados deste atraso.</p>';
                return;
            }

            renderizarModalAtraso(data);
        } catch (_) {
            erro.textContent = 'Falha de comunicação com o servidor.';
            chat.innerHTML = '<p class="nota-empty">Não foi possível carregar o comunicado automático.</p>';
        }
    }

    async function reenviarEmailAtraso(idPedido, btn) {
        if (!idPedido) return;
        const erro = document.getElementById('notaErro');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Enviando...';
        }
        erro.textContent = '';
        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const fd = new FormData();
            fd.append('acao', 'reenviar_email');
            fd.append('id_pedido', String(idPedido));
            const res = await fetch('../api/pedido_atraso_nota.php', {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
                body: fd,
            });
            const data = await res.json();
            if (!data.ok) {
                erro.textContent = data.erro || 'Não foi possível reenviar o e-mail automático.';
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Reenviar e-mail';
                }
                return;
            }
            renderizarModalAtraso(data);
        } catch (_) {
            erro.textContent = 'Falha de comunicação ao tentar reenviar o e-mail.';
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Reenviar e-mail';
            }
        }
    }

    function fecharNotaAtraso() {
        const modal = document.getElementById('modalNotaAtraso');
        if (!modal || !modal.classList.contains('open')) return;
        modal.classList.remove('open');
        document.body.classList.remove('preview-pedido-aberto');
    }

    document.getElementById('modalNotaAtraso').addEventListener('click', function (e) {
        if (e.target === this) fecharNotaAtraso();
    });

    /* Sincronização silenciosa em segundo plano dos e-mails automáticos de atraso pendentes */
    <?php if ($db_ok && $kpiAtrasados > 0): ?>
    window.addEventListener('DOMContentLoaded', function () {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const fd = new FormData();
        fd.append('acao', 'sincronizar_atrasos');
        fetch('../api/pedido_atraso_nota.php', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
            body: fd,
            keepalive: true,
        }).catch(function () {});
    });
    <?php endif; ?>

    

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function formatDateBr(rawDate) {
        const txt = String(rawDate || '').trim();
        if (!txt || txt.startsWith('0000-00-00')) return '';

        const isoMatch = txt.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}:\d{2})?$/);
        if (isoMatch) {
            return `${isoMatch[3]}/${isoMatch[2]}/${isoMatch[1]}`;
        }

        const brMatch = txt.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
        if (brMatch) {
            return txt;
        }

        return txt;
    }

    /* Fecha preview ao clicar no overlay */
    document.getElementById('modalPreview').addEventListener('click', function (e) {
        if (e.target === this) fecharPreview();
    });

    document.getElementById('modalRenovacaoPedido').addEventListener('click', function (e) {
        if (e.target === this) fecharRenovacaoPedido();
    });

    /* ── Modal avaliar devolução (finalizar pedido) ── */
    let finItensEstado = [];

    function faceSvgDevolucao(tipo) {
        if (tipo === 'feliz') {
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2.5 4 2.5 4-2.5 4-2.5"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>';
        }
        if (tipo === 'meio') {
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="8.5" y1="15" x2="15.5" y2="15"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>';
        }
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M16 16s-1.5-2.5-4-2.5S8 16 8 16"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>';
    }

    function atualizarResumoDivisaoItem(idx) {
        const st = finItensEstado[idx];
        if (!st) return;
        const hintEl = document.getElementById('finSplit-' + idx);
        if (!hintEl) return;
        const qtdProb = Math.max(1, Math.min(st.qtd, Number(st.qtd_problema) || 1));
        st.qtd_problema = qtdProb;
        const qtdOk = st.qtd - qtdProb;
        const destLabel = (st.nota === 'meio' || st.destino === 'manutencao') ? 'Em manutenção' : 'Indisponíveis';
        const partes = [`${qtdProb} → ${destLabel}`];
        if (qtdOk > 0) {
            partes.push(`${qtdOk} → Disponíveis`);
        }
        hintEl.textContent = partes.join(' · ');
    }

    function selecionarCarinhaDevolucao(idx, nota) {
        const st = finItensEstado[idx];
        if (!st) return;
        st.nota = nota;
        if (nota === 'meio') {
            st.destino = 'manutencao';
        } else if (nota === 'triste' && !st.destinoUsuarioAlterou) {
            st.destino = 'indisponivel';
        }

        const card = document.getElementById('finCard-' + idx);
        if (!card) return;
        card.querySelectorAll('.fin-face-btn').forEach(function (b) {
            const ativo = b.getAttribute('data-nota') === nota;
            b.classList.toggle('ativo', ativo);
            b.setAttribute('aria-pressed', ativo ? 'true' : 'false');
        });

        const det = document.getElementById('finDet-' + idx);
        const destWrap = document.getElementById('finDestWrap-' + idx);
        const destSelect = document.getElementById('finDest-' + idx);
        if (nota === 'feliz') {
            det.hidden = true;
        } else {
            det.hidden = false;
            if (destWrap) destWrap.hidden = nota !== 'triste';
            if (destSelect) destSelect.value = st.destino;
            atualizarResumoDivisaoItem(idx);
        }
    }

    function abrirModalFinalizar(idPedido) {
        fecharMenusAbertos();
        const card = document.getElementById('card-' + idPedido);
        if (!card) return;

        const resumo = JSON.parse(card.getAttribute('data-resumo') || '{}');
        const itens = JSON.parse(card.getAttribute('data-itens') || '[]');
        const nomeEstudante = card.getAttribute('data-nome') || 'Estudante';

        document.getElementById('finPedidoId').value = String(idPedido);
        document.getElementById('finTitulo').textContent = resumo.numero
            ? `Avaliar devolução · Pedido #${resumo.numero}`
            : `Avaliar devolução · Pedido #${idPedido}`;
        document.getElementById('finSubtitulo').textContent = `Solicitado por ${nomeEstudante}`;

        finItensEstado = itens.map(function (it) {
            const qtdTotal = Math.max(1, Number(it.qtd_aprovada != null ? it.qtd_aprovada : it.qtd_solicitada) || 1);
            return {
                id_item: Number(it.id_item || 0),
                id_comp: Number(it.id_comp || 0),
                nome_comp: String(it.nome_comp || 'Componente'),
                imagem_url: String(it.imagem_url || ''),
                qtd: qtdTotal,
                nota: 'feliz',
                qtd_problema: 1,
                destino: 'indisponivel',
                destinoUsuarioAlterou: false,
                observacao: '',
            };
        });

        const listEl = document.getElementById('finItemsList');
        if (finItensEstado.length === 0) {
            listEl.innerHTML = '<p class="preview-empty">Nenhum item encontrado neste pedido.</p>';
        } else {
            listEl.innerHTML = finItensEstado.map(function (st, idx) {
                const thumb = st.imagem_url
                    ? `<img src="${escapeHtml(st.imagem_url)}" alt="" class="fin-item-thumb">`
                    : '<div class="fin-item-thumb-ph" aria-hidden="true">📦</div>';
                const qtdUnLabel = st.qtd === 1 ? '1 unidade devolvida' : `${st.qtd} unidades devolvidas`;
                return `
                    <div class="fin-item-card" id="finCard-${idx}">
                        <div class="fin-item-head">
                            ${thumb}
                            <div>
                                <p class="fin-item-nome">${escapeHtml(st.nome_comp)}</p>
                                <p class="fin-item-qtd">${escapeHtml(qtdUnLabel)}</p>
                            </div>
                        </div>
                        <div class="fin-faces" role="group" aria-label="Avaliação de ${escapeHtml(st.nome_comp)}">
                            <button type="button" class="fin-face-btn ativo" data-nota="feliz" aria-pressed="true" onclick="selecionarCarinhaDevolucao(${idx}, 'feliz')">
                                ${faceSvgDevolucao('feliz')}
                                <span class="fin-face-label">Sem problemas</span>
                                <span class="fin-face-sub">Volta a disponíveis</span>
                            </button>
                            <button type="button" class="fin-face-btn" data-nota="meio" aria-pressed="false" onclick="selecionarCarinhaDevolucao(${idx}, 'meio')">
                                ${faceSvgDevolucao('meio')}
                                <span class="fin-face-label">Com avaria</span>
                                <span class="fin-face-sub">Vai p/ manutenção</span>
                            </button>
                            <button type="button" class="fin-face-btn" data-nota="triste" aria-pressed="false" onclick="selecionarCarinhaDevolucao(${idx}, 'triste')">
                                ${faceSvgDevolucao('triste')}
                                <span class="fin-face-label">Danificado</span>
                                <span class="fin-face-sub">Vai p/ indisponíveis</span>
                            </button>
                        </div>
                        <div class="fin-detalhes" id="finDet-${idx}" hidden>
                            <div class="fin-detalhes-row">
                                <div>
                                    <label for="finQtd-${idx}">Quantas unidades com problema?</label>
                                    <input type="number" id="finQtd-${idx}" min="1" max="${st.qtd}" value="${st.qtd === 1 ? 1 : 1}" oninput="finItensEstado[${idx}].qtd_problema = Number(this.value) || 1; atualizarResumoDivisaoItem(${idx});">
                                </div>
                                <div id="finDestWrap-${idx}" hidden>
                                    <label for="finDest-${idx}">Destino das unidades</label>
                                    <select id="finDest-${idx}" onchange="finItensEstado[${idx}].destino = this.value; finItensEstado[${idx}].destinoUsuarioAlterou = true; atualizarResumoDivisaoItem(${idx});">
                                        <option value="indisponivel">Indisponíveis (dano grave / perdido)</option>
                                        <option value="manutencao">Em manutenção (tem conserto)</option>
                                    </select>
                                </div>
                            </div>
                            <p class="fin-split-hint" id="finSplit-${idx}"></p>
                            <div>
                                <label for="finObs-${idx}">Observação do problema (opcional)</label>
                                <input type="text" id="finObs-${idx}" maxlength="180" placeholder="Ex.: pino torto, cabo rompido, não liga..." oninput="finItensEstado[${idx}].observacao = this.value;">
                            </div>
                        </div>
                    </div>
                `;
            }).join('');
        }

        const modal = document.getElementById('modalFinalizar');
        modal.classList.add('open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('preview-pedido-aberto');
        document.getElementById('btnConfirmarDevolucao').focus();
    }

    function fecharModalFinalizar() {
        const modal = document.getElementById('modalFinalizar');
        if (!modal || !modal.classList.contains('open')) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('preview-pedido-aberto');
    }

    document.getElementById('modalFinalizar').addEventListener('click', function (e) {
        if (e.target === this) fecharModalFinalizar();
    });

    document.getElementById('formFinalizar').addEventListener('submit', function () {
        const payload = finItensEstado.map(function (st) {
            return {
                id_item: st.id_item,
                id_comp: st.id_comp,
                nota: st.nota,
                qtd_problema: Math.max(1, Math.min(st.qtd, Number(st.qtd_problema) || 1)),
                destino: st.nota === 'meio' ? 'manutencao' : st.destino,
                observacao: (st.observacao || '').trim(),
            };
        });
        document.getElementById('finAvaliacaoJson').value = JSON.stringify(payload);
    });
</script>

</body>
</html>
