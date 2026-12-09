<?php
require_once '../includes/auth_check.php';
checkAccess(['laboratorista', 'admin']);

$urlPainelInicial = (($_SESSION['auth_user']['perfil'] ?? '') === 'admin' && ($_SESSION['admin_visualizacao'] ?? '') !== 'laboratorista')
    ? '../pages_admin/index.php'
    : './index.php';

require_once '../../src/config/database.php';
require_once '../../src/services/estoque.php';
require_once '../../src/services/auditoria_admin.php';
require_once '../../src/services/componente_descricao.php';

$descricoesTags = [
    'categoria'      => 'Categoria a que este item pertence no catálogo.',
    'limite_com'     => 'Quantidade máxima deste item que um estudante pode solicitar por pedido.',
    'limite_sem'     => 'Este item não possui limite máximo de unidades por pedido.',
    'em_estoque'     => 'Unidades no laboratório.',
    'aptas'          => 'Unidades em boas condições de uso, incluindo as que ficam retidas no estoque mínimo.',
    'disponiveis'    => 'Unidades liberadas para novos empréstimos agora, acima do estoque mínimo.',
    'sem_disponivel' => 'Nenhuma unidade liberada para novos pedidos no momento.',
    'emprestados'    => 'Unidades comprometidas em pedidos ativos (já retiradas por estudantes ou aprovadas aguardando retirada).',
    'manutencao'     => 'Unidades separadas para reparo ou testes técnicos antes de voltarem ao uso.',
    'indisponiveis'  => 'Unidades danificadas ou fora de operação que não podem ser emprestadas.',
];
$tooltipTag = static function (string $texto): void { ?>
    <span class="stock-help-text" role="tooltip"><?= htmlspecialchars($texto) ?></span>
<?php };

$upload_dir = __DIR__ . '/../assets/img/componentes/';
// Salva URL independente de subpasta (/assets/img/componentes/...) para portabilidade XAMPP <-> Alwaysdata.
$upload_url_base = '/assets/img/componentes/';
$hojeEstoque = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
$atorId = (int) ($_SESSION['auth_user']['id'] ?? $_SESSION['auth_user']['id_user'] ?? 0);

$getCols = static function (PDO $pdo, string $table): array {
    $stmt = $pdo->prepare('
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
    ');
    $stmt->execute(['table' => $table]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
};

/* ══════════════════════════════════════════
   HANDLER DE AÇÕES (POST — PRG pattern)
══════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirCsrfGeral();
    $action  = $_POST['action']  ?? '';
    $id_comp = (int) ($_POST['id_comp'] ?? 0);
    $feedback = '';
    $feedbackType = '';

    $retQuery = [];
    foreach (['ret_q' => 'q', 'ret_cat' => 'cat', 'ret_situacao' => 'situacao'] as $postKey => $getKey) {
        $val = trim((string) ($_POST[$postKey] ?? ''));
        if ($val !== '') {
            $retQuery[$getKey] = $val;
        }
    }

    if ($id_comp > 0) {
        try {
            $pdo = db();
            garantirColunaEspecificacoes($pdo);
            $compCols = $getCols($pdo, 'Componente');
            $temManutCol = in_array('qtd_manutencao', $compCols, true);
            $temIndispCol = in_array('qtd_indisponivel', $compCols, true);
            $temMovTable = !empty($getCols($pdo, 'Movimentacao_Estoque'));

            $registrarMov = static function (PDO $pdo, int $idComp, int $idUser, string $tipo, int $qtd, string $data, string $motivo) use ($temMovTable): void {
                if (!$temMovTable || $qtd <= 0 || $idUser <= 0) {
                    return;
                }
                $pdo->prepare('
                    INSERT INTO Movimentacao_Estoque (id_comp, id_user, tipo, quantidade, data, motivo)
                    VALUES (:id_comp, :id_user, :tipo, :qtd, :data, :motivo)
                ')->execute([
                    'id_comp' => $idComp,
                    'id_user' => $idUser,
                    'tipo' => $tipo,
                    'qtd' => $qtd,
                    'data' => $data,
                    'motivo' => mb_substr($motivo, 0, 255, 'UTF-8'),
                ]);
            };

            if ($action === 'editar') {
                $nome = trim((string) ($_POST['nome'] ?? ''));
                $especificacoesLista = especificacoesParaLista($_POST['especificacoes'] ?? '');
                $errosSpec = validarEspecificacoes($especificacoesLista);
                if (!empty($errosSpec)) {
                    throw new RuntimeException($errosSpec[0]);
                }
                $especificacoes = implode("\n", $especificacoesLista);
                $descricao = normalizarDescricaoCompleta($_POST['descricao'] ?? '');
                if (mb_strlen($descricao) > DESCRICAO_COMPLETA_MAX_CARACTERES) {
                    throw new RuntimeException('Descrição completa deve ter no máximo ' . DESCRICAO_COMPLETA_MAX_CARACTERES . ' caracteres.');
                }
                $motivoAjuste = trim((string) ($_POST['motivo_ajuste'] ?? ''));

                if ($nome === '') {
                    throw new RuntimeException('Informe o nome do item.');
                }

                $pdo->beginTransaction();

                $selAtuais = 'id_comp, id_cat, nome, descricao, qtd_disponivel, qtd_max_user, nivel_minimo, status_atual, imagem_url'
                    . ($temManutCol ? ', COALESCE(qtd_manutencao, 0) AS qtd_manutencao' : ', 0 AS qtd_manutencao')
                    . ($temIndispCol ? ', COALESCE(qtd_indisponivel, 0) AS qtd_indisponivel' : ', 0 AS qtd_indisponivel');
                $stmtAtual = $pdo->prepare("SELECT {$selAtuais} FROM Componente WHERE id_comp = :id FOR UPDATE");
                $stmtAtual->execute(['id' => $id_comp]);
                $atual = $stmtAtual->fetch(PDO::FETCH_ASSOC);

                if (!$atual) {
                    throw new RuntimeException('Item não encontrado.');
                }
                $versaoEdicao = $_POST['versao_estoque'] ?? '';
                if (!is_string($versaoEdicao) || !hash_equals(estoqueVersaoEdicao($atual), $versaoEdicao)) {
                    throw new RuntimeException('O estoque mudou desde que você abriu a edição. Abra o item novamente e confira as quantidades antes de salvar.');
                }

                $qtdManutNova = $temManutCol ? max(0, (int) ($_POST['qtd_manutencao'] ?? $atual['qtd_manutencao'])) : 0;
                $qtdIndispNova = $temIndispCol ? max(0, (int) ($_POST['qtd_indisponivel'] ?? $atual['qtd_indisponivel'])) : 0;
                if (isset($_POST['qtd_disponivel']) && !array_key_exists('qtd_total_estoque', $_POST)) {
                    // Compatibilidade com o formulário que enviava diretamente a quantidade de unidades boas.
                    $qtdDispNova = max(0, (int) $_POST['qtd_disponivel']);
                } else {
                    $totalAnterior = (int) $atual['qtd_disponivel'] + (int) $atual['qtd_manutencao'] + (int) $atual['qtd_indisponivel'];
                    $totalNovo = filter_var($_POST['qtd_total_estoque'] ?? $totalAnterior, FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0, 'max_range' => 3 * 2147483647],
                    ]);
                    if ($totalNovo === false || $qtdManutNova + $qtdIndispNova > $totalNovo) {
                        throw new RuntimeException('A soma de unidades em manutenção e indisponíveis deve caber no total em estoque.');
                    }
                    $qtdDispNova = $totalNovo - $qtdManutNova - $qtdIndispNova;
                }
                if (max($qtdDispNova, $qtdManutNova, $qtdIndispNova) > 2147483647) {
                    throw new RuntimeException('Quantidade de unidades acima do limite permitido.');
                }

                $imagem_url_nova = null;
                $file = $_FILES['imagem'] ?? null;
                if ($file && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if ((int) $file['error'] === UPLOAD_ERR_OK && (int) ($file['size'] ?? 0) <= 5 * 1024 * 1024) {
                        $finfo = new finfo(FILEINFO_MIME_TYPE);
                        $mime = $finfo->file((string) ($file['tmp_name'] ?? ''));
                        $extPorMime = [
                            'image/jpeg' => 'jpg',
                            'image/png'  => 'png',
                            'image/gif'  => 'gif',
                            'image/webp' => 'webp',
                        ];

                        if (isset($extPorMime[$mime])) {
                            if (!is_dir($upload_dir)) {
                                @mkdir($upload_dir, 0755, true);
                            }

                            if (is_dir($upload_dir) && is_writable($upload_dir)) {
                                $fname = 'comp_' . uniqid('', true) . '.' . $extPorMime[$mime];
                                $destino = $upload_dir . $fname;

                                if (move_uploaded_file((string) $file['tmp_name'], $destino)) {
                                    $imagem_url_nova = $upload_url_base . $fname;
                                }
                            }
                        } else {
                            throw new RuntimeException('Formato de imagem inválido. Use JPG, PNG, GIF ou WebP.');
                        }
                    } else {
                        throw new RuntimeException('A imagem excede o limite de 5 MB ou falhou no envio.');
                    }
                }

                $idCatNovo = (int) $atual['id_cat'];
                if (isset($_POST['id_cat']) && (int) $_POST['id_cat'] > 0) {
                    $candCat = (int) $_POST['id_cat'];
                    $stmtCat = $pdo->prepare('SELECT 1 FROM Categoria WHERE id_cat = :id LIMIT 1');
                    $stmtCat->execute(['id' => $candCat]);
                    if ($stmtCat->fetchColumn()) {
                        $idCatNovo = $candCat;
                    }
                }

                $qtdMaxUserNovo = array_key_exists('qtd_max_user', $_POST)
                    ? max(0, (int) $_POST['qtd_max_user'])
                    : (int) $atual['qtd_max_user'];

                $minimoNovo = max(0, (int) ($_POST['nivel_minimo'] ?? $atual['nivel_minimo']));
                $statusNovo = estoqueSituacao($qtdDispNova, $minimoNovo);

                $sets = [
                    'id_cat = :id_cat',
                    'nome = :nome',
                    'descricao = :descricao',
                    'especificacoes = :especificacoes',
                    'qtd_disponivel = :qtd_disponivel',
                    'qtd_max_user = :qtd_max_user',
                    'nivel_minimo = :nivel_minimo',
                    'status_atual = :status_atual',
                ];
                $params = [
                    'id_cat' => $idCatNovo,
                    'nome' => $nome,
                    'descricao' => $descricao,
                    'especificacoes' => $especificacoes,
                    'qtd_disponivel' => $qtdDispNova,
                    'qtd_max_user' => $qtdMaxUserNovo,
                    'nivel_minimo' => $minimoNovo,
                    'status_atual' => $statusNovo,
                    'id' => $id_comp,
                ];

                if ($temManutCol) {
                    $sets[] = 'qtd_manutencao = :qtd_manutencao';
                    $params['qtd_manutencao'] = $qtdManutNova;
                }
                if ($temIndispCol) {
                    $sets[] = 'qtd_indisponivel = :qtd_indisponivel';
                    $params['qtd_indisponivel'] = $qtdIndispNova;
                }
                if ($imagem_url_nova !== null) {
                    $sets[] = 'imagem_url = :imagem_url';
                    $params['imagem_url'] = $imagem_url_nova;
                }

                $pdo->prepare('UPDATE Componente SET ' . implode(', ', $sets) . ' WHERE id_comp = :id')->execute($params);

                /* Registra movimentações reais de estoque no histórico */
                $deltaDisp = $qtdDispNova - (int) $atual['qtd_disponivel'];
                $deltaManut = $qtdManutNova - (int) $atual['qtd_manutencao'];
                $deltaIndisp = $qtdIndispNova - (int) $atual['qtd_indisponivel'];
                $sufixoMotivo = $motivoAjuste !== '' ? ' — ' . $motivoAjuste : '';

                $dispRestante = $deltaDisp;
                if ($deltaManut < 0 && $dispRestante > 0) {
                    $consertadas = min($dispRestante, -$deltaManut);
                    $registrarMov($pdo, $id_comp, $atorId, 'conserto', $consertadas, $hojeEstoque, 'Unidade(s) consertada(s) e devolvida(s) ao estoque disponível' . $sufixoMotivo);
                    $dispRestante -= $consertadas;
                } elseif ($deltaManut > 0) {
                    $registrarMov($pdo, $id_comp, $atorId, 'manutencao', $deltaManut, $hojeEstoque, 'Ajuste manual para manutenção' . $sufixoMotivo);
                    if ($dispRestante < 0) {
                        $dispRestante += min(-$dispRestante, $deltaManut);
                    }
                }

                if ($deltaIndisp < 0 && $dispRestante > 0) {
                    $recuperadas = min($dispRestante, -$deltaIndisp);
                    $registrarMov($pdo, $id_comp, $atorId, 'recuperacao', $recuperadas, $hojeEstoque, 'Unidade(s) recuperada(s) para disponível' . $sufixoMotivo);
                    $dispRestante -= $recuperadas;
                } elseif ($deltaIndisp > 0) {
                    $registrarMov($pdo, $id_comp, $atorId, 'indisponivel', $deltaIndisp, $hojeEstoque, 'Marcado manualmente como indisponível' . $sufixoMotivo);
                    if ($dispRestante < 0) {
                        $dispRestante += min(-$dispRestante, $deltaIndisp);
                    }
                }

                if ($dispRestante > 0) {
                    $registrarMov($pdo, $id_comp, $atorId, 'ajuste_entrada', $dispRestante, $hojeEstoque, 'Entrada manual de estoque no catálogo' . $sufixoMotivo);
                } elseif ($dispRestante < 0) {
                    $registrarMov($pdo, $id_comp, $atorId, 'ajuste_saida', -$dispRestante, $hojeEstoque, 'Saída manual de estoque no catálogo' . $sufixoMotivo);
                }

                $pdo->commit();

                registrarAuditoriaSeAdmin($pdo, 'componente_editado', 'Componente', [
                    'id_comp' => $id_comp,
                    'nome' => $nome,
                ]);

                /* Apagar imagem antiga após commit */
                if ($imagem_url_nova !== null && !empty($atual['imagem_url'])) {
                    $imgAntigaPath = ltrim((string) $atual['imagem_url'], '/');
                    if (substr($imgAntigaPath, 0, 23) === 'C.I.R.C.U.I.T.O/public/') {
                        $imgAntigaPath = substr($imgAntigaPath, 23);
                    }
                    if (substr($imgAntigaPath, 0, 7) === 'public/') {
                        $imgAntigaPath = substr($imgAntigaPath, 7);
                    }
                    $pathAntigo = dirname(__DIR__) . '/' . $imgAntigaPath;
                    if (is_file($pathAntigo)) {
                        @unlink($pathAntigo);
                    }
                }

                $feedback = 'Alterações salvas com sucesso.';
                $feedbackType = 'sucesso';
            }

            elseif ($action === 'consertar_manutencao') {
                if (!$temManutCol) {
                    throw new RuntimeException('Coluna de manutenção indisponível.');
                }
                $pdo->beginTransaction();
                $stmtLock = $pdo->prepare('SELECT nome, qtd_disponivel, nivel_minimo, COALESCE(qtd_manutencao, 0) AS qtd_manutencao FROM Componente WHERE id_comp = :id FOR UPDATE');
                $stmtLock->execute(['id' => $id_comp]);
                $row = $stmtLock->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    throw new RuntimeException('Item não encontrado.');
                }
                $manutAtual = (int) $row['qtd_manutencao'];
                if ($manutAtual <= 0) {
                    throw new RuntimeException('Este item não possui unidades em manutenção.');
                }
                $novaDisp = (int) $row['qtd_disponivel'] + 1;
                $novaManut = $manutAtual - 1;
                $novoStatus = estoqueSituacao($novaDisp, (int) $row['nivel_minimo']);

                $pdo->prepare('UPDATE Componente SET qtd_disponivel = :d, qtd_manutencao = :m, status_atual = :s WHERE id_comp = :id')
                    ->execute(['d' => $novaDisp, 'm' => $novaManut, 's' => $novoStatus, 'id' => $id_comp]);

                $registrarMov($pdo, $id_comp, $atorId, 'conserto', 1, $hojeEstoque, '1 unidade consertada e retornada ao estoque disponível');
                $pdo->commit();

                registrarAuditoriaSeAdmin($pdo, 'componente_consertado', 'Componente', [
                    'id_comp' => $id_comp,
                    'nome' => (string) $row['nome'],
                ]);

                $feedback = '1 unidade de "' . $row['nome'] . '" retornou de manutenção para disponível.';
                $feedbackType = 'sucesso';
            }

            elseif ($action === 'deletar') {
                $stmtVinculos = $pdo->prepare('SELECT COUNT(*) FROM Item_Pedido WHERE id_comp = :id');
                $stmtVinculos->execute(['id' => $id_comp]);
                $totalVinculos = (int) $stmtVinculos->fetchColumn();

                if ($totalVinculos > 0) {
                    throw new RuntimeException(
                        'Não é possível excluir este item porque ele está vinculado a ' . $totalVinculos . ' pedido(s).'
                    );
                }

                $stmtNomeComp = $pdo->prepare('SELECT nome FROM Componente WHERE id_comp = :id');
                $stmtNomeComp->execute(['id' => $id_comp]);
                $nomeCompExcluido = (string) ($stmtNomeComp->fetchColumn() ?: '');

                $pdo->beginTransaction();
                if ($temMovTable) {
                    $pdo->prepare('DELETE FROM Movimentacao_Estoque WHERE id_comp = :id')->execute(['id' => $id_comp]);
                }
                $stmtExcluir = $pdo->prepare('DELETE FROM Componente WHERE id_comp = :id');
                $stmtExcluir->execute(['id' => $id_comp]);

                if ($stmtExcluir->rowCount() === 0) {
                    throw new RuntimeException('Item não encontrado.');
                }
                $pdo->commit();

                registrarAuditoriaSeAdmin($pdo, 'componente_excluido', 'Componente', [
                    'id_comp' => $id_comp,
                    'nome' => $nomeCompExcluido,
                ]);

                $feedback = 'Item excluído com sucesso.';
                $feedbackType = 'sucesso';
            }

        } catch (RuntimeException $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $feedback = $e->getMessage();
            $feedbackType = 'erro';
        } catch (Throwable) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $feedback = 'Não foi possível concluir a ação. Tente novamente.';
            $feedbackType = 'erro';
        }
    }

    if ($feedback !== '') {
        $retQuery['feedback'] = $feedback;
        $retQuery['feedback_type'] = $feedbackType;
    }
    $redirect = './catalogo.php' . (!empty($retQuery) ? '?' . http_build_query($retQuery) : '');
    header('Location: ' . $redirect);
    exit;
}

/* ══════════════════════════════════════════
   BUSCA COMPONENTES, CATEGORIAS E RESUMO
══════════════════════════════════════════ */
$page_title = 'Gerenciar itens';
require_once '../includes/header.php';

$itens       = [];
$categorias  = [];
$db_ok       = false;
$busca       = trim((string) ($_GET['q'] ?? ''));
$filtroCat   = (int) ($_GET['cat'] ?? 0);
$filtroSit   = trim((string) ($_GET['situacao'] ?? ''));
$destaqueId  = (int) ($_GET['id'] ?? 0);
$cadastro    = (string) ($_GET['cadastro'] ?? '');
$feedback    = trim((string) ($_GET['feedback'] ?? ''));
$feedbackType = (string) ($_GET['feedback_type'] ?? '');

$resumoEstoque = [
    'itens' => 0,
    'disponiveis' => 0,
    'manutencao' => 0,
    'itens_indisponiveis' => 0,
];

try {
    $pdo = db();
    garantirColunaEspecificacoes($pdo);
    $compCols = $getCols($pdo, 'Componente');
    $temManutCol = in_array('qtd_manutencao', $compCols, true);
    $temIndispCol = in_array('qtd_indisponivel', $compCols, true);
    $manutSql = $temManutCol ? 'COALESCE(c.qtd_manutencao, 0)' : '0';
    $indispSql = $temIndispCol ? 'COALESCE(c.qtd_indisponivel, 0)' : '0';
    $disponibilidadeSql = "(COALESCE(c.status_atual, 'disponivel') = 'disponivel' AND c.qtd_disponivel > GREATEST(COALESCE(c.nivel_minimo, 0), 0))";
    $manutencaoSql = "(c.status_atual IN ('manutencao', 'em-manutencao', 'em_manutencao') OR {$manutSql} > 0)";

    $categorias = $pdo->query('SELECT id_cat, nome FROM Categoria ORDER BY nome ASC')->fetchAll(PDO::FETCH_ASSOC);

    /* Totais globais para a faixa de resumo */
    $rowTot = $pdo->query("
        SELECT
            COUNT(*) AS total_itens,
            COALESCE(SUM(CASE WHEN {$disponibilidadeSql} THEN c.qtd_disponivel - GREATEST(COALESCE(c.nivel_minimo, 0), 0) ELSE 0 END), 0) AS total_disp,
            COUNT(CASE WHEN {$manutencaoSql} THEN 1 END) AS itens_manutencao,
            COUNT(CASE WHEN NOT {$disponibilidadeSql} THEN 1 END) AS itens_indisponiveis
        FROM Componente c
    ")->fetch(PDO::FETCH_ASSOC);
    if ($rowTot) {
        $resumoEstoque['itens'] = (int) $rowTot['total_itens'];
        $resumoEstoque['disponiveis'] = (int) $rowTot['total_disp'];
        $resumoEstoque['manutencao'] = (int) $rowTot['itens_manutencao'];
        $resumoEstoque['itens_indisponiveis'] = (int) $rowTot['itens_indisponiveis'];
    }

    $whereParts = [];
    $params = [];

    if ($destaqueId > 0 && $busca === '' && $filtroCat <= 0 && $filtroSit === '') {
        $whereParts[] = 'c.id_comp = :destaque_id';
        $params['destaque_id'] = $destaqueId;
    }

    if ($busca !== '') {
        $whereParts[] = '(c.nome LIKE :busca OR cat.nome LIKE :busca2 OR c.descricao LIKE :busca3 OR c.especificacoes LIKE :busca4)';
        $params['busca']  = '%' . $busca . '%';
        $params['busca2'] = '%' . $busca . '%';
        $params['busca3'] = '%' . $busca . '%';
        $params['busca4'] = '%' . $busca . '%';
    }
    if ($filtroCat > 0) {
        $whereParts[] = 'c.id_cat = :cat';
        $params['cat'] = $filtroCat;
    }
    if ($filtroSit === 'disponivel') {
        $whereParts[] = $disponibilidadeSql;
    } elseif ($filtroSit === 'manutencao') {
        $whereParts[] = $manutencaoSql;
    } elseif ($filtroSit === 'indisponivel') {
        $whereParts[] = 'NOT ' . $disponibilidadeSql;
    }

    $whereSql = !empty($whereParts) ? 'WHERE ' . implode(' AND ', $whereParts) : '';

    $itemPedidoCols = $getCols($pdo, 'Item_Pedido');
    $qtdUsoSql = in_array('qtd_aprovada', $itemPedidoCols, true)
        ? 'COALESCE(ip.qtd_aprovada, ip.qtd_solicitada)'
        : 'ip.qtd_solicitada';

    $stmt = $pdo->prepare("
        SELECT
            c.id_comp,
            c.id_cat,
            c.nome,
            c.descricao,
            c.especificacoes,
            c.qtd_disponivel,
            {$manutSql} AS qtd_manutencao,
            {$indispSql} AS qtd_indisponivel,
            c.qtd_max_user,
            c.nivel_minimo,
            c.imagem_url,
            c.status_atual,
            cat.nome AS cat_nome,
            COALESCE(uso.reservados, 0) AS reservados,
            COALESCE(uso.emprestados, 0) AS emprestados
        FROM Componente c
        JOIN Categoria cat ON cat.id_cat = c.id_cat
        LEFT JOIN (
            SELECT ip.id_comp,
                   SUM(CASE WHEN p.status IN ('aprovado', 'em-separacao', 'pronto-para-retirada')
                                 AND p.data_devolucao_real IS NULL
                            THEN {$qtdUsoSql} ELSE 0 END) AS reservados,
                   SUM(CASE WHEN p.status IN ('em-andamento', 'em-atraso', 'renovacao-solicitada')
                                 AND p.data_devolucao_real IS NULL
                            THEN {$qtdUsoSql} ELSE 0 END) AS emprestados
            FROM Item_Pedido ip
            JOIN Pedido p ON p.id_pedido = ip.id_pedido
            WHERE p.status IN ('aprovado', 'em-separacao', 'pronto-para-retirada',
                               'em-andamento', 'em-atraso', 'renovacao-solicitada')
              AND p.data_devolucao_real IS NULL
            GROUP BY ip.id_comp
        ) uso ON uso.id_comp = c.id_comp
        {$whereSql}
        ORDER BY cat.nome, c.nome
    ");
    $stmt->execute($params);
    $itens = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $db_ok = true;

} catch (Throwable) {
    /* BD indisponível */
}

$filtrosAtivos = ($busca !== '' || $filtroCat > 0 || $filtroSit !== '' || $destaqueId > 0);
?>

<link rel="stylesheet" href="<?= htmlspecialchars($basePath . '/assets/css/especificacoes-editor.css?v=1', ENT_QUOTES, 'UTF-8') ?>">
<style>
    /* ══════════════════════════════════════════
       CONTEÚDO PRINCIPAL
    ══════════════════════════════════════════ */
    .main {
        padding: 48px 48px 80px;
        max-width: 1300px;
        margin: 0 auto;
    }

    .page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 26px;
    }

    .page-title {
        font-size: 3rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.1;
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
        transition: background-color 0.15s;
        flex-shrink: 0;
    }

    .btn-back:hover { background-color: var(--bg-controle-hover); }
    .btn-back svg   { width: 20px; height: 20px; }

    /* ── Faixa de resumo rápido do estoque ── */
    .estoque-kpis {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 26px;
    }

    .kpi-card {
        display: flex;
        flex-direction: column;
        gap: 4px;
        padding: 15px 18px;
        border-radius: 14px;
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        text-decoration: none;
        transition: border-color 0.15s, background-color 0.15s;
    }

    .kpi-card:hover {
        border-color: var(--borda-foco);
        background-color: var(--bg-hover-linha);
    }

    .kpi-card.ativo {
        border-color: var(--borda-destaque);
        background-color: var(--bg-controle-alt);
    }

    .kpi-label {
        font-size: 0.76rem;
        font-weight: 600;
        color: var(--texto-suave);
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }

    .kpi-val {
        font-size: 1.55rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.15;
    }

    .kpi-card.verde .kpi-val   { color: var(--cor-sucesso); }
    .kpi-card.amarelo .kpi-val { color: var(--cor-alerta); }
    .kpi-card.vermelho .kpi-val { color: var(--cor-erro-claro); }

    /* ── Toolbar: busca + filtros + cadastro ─ */
    .toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: center;
        margin-bottom: 28px;
    }

    .search-wrap {
        flex: 1 1 280px;
        position: relative;
        min-width: 220px;
    }

    .search-wrap input {
        width: 100%;
        padding: 11px 44px 11px 18px;
        background-color: var(--bg-modal);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 50px;
        color: var(--texto-principal);
        font-size: 0.88rem;
        outline: none;
        transition: border-color 0.2s;
    }

    .search-wrap input::placeholder { color: var(--texto-auxiliar); }
    .search-wrap input:focus        { border-color: var(--borda-foco); }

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
    }

    .filter-select {
        padding: 10px 14px;
        background-color: var(--bg-modal);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 12px;
        color: var(--texto-principal);
        font-size: 0.86rem;
        font-family: inherit;
        outline: none;
        cursor: pointer;
        max-width: 200px;
    }

    .filter-select:focus { border-color: var(--borda-foco); }

    .btn-limpar-filtros {
        padding: 10px 14px;
        border-radius: 12px;
        border: 1px solid var(--borda-forte);
        color: var(--texto-suave);
        font-size: 0.84rem;
        font-weight: 600;
        text-decoration: none;
        white-space: nowrap;
        transition: color 0.15s, border-color 0.15s;
    }

    .btn-limpar-filtros:hover {
        color: var(--texto-principal);
        border-color: var(--borda-destaque);
    }

    .toolbar-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-left: auto;
        flex-wrap: wrap;
    }

    .btn-cadastrar {
        padding: 11px 22px;
        background-color: var(--bg-acao-primaria);
        border: none;
        border-radius: 50px;
        color: var(--texto-acao-primaria);
        font-size: 0.88rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 7px;
        transition: background-color 0.15s;
    }

    .btn-cadastrar:hover { background-color: var(--bg-acao-primaria-hover); }

    .btn-cadastrar-sec {
        padding: 11px 20px;
        background-color: transparent;
        border: 1.5px solid var(--borda-foco);
        border-radius: 50px;
        color: var(--texto-principal);
        font-size: 0.88rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 7px;
        transition: border-color 0.15s, background-color 0.15s;
    }

    .btn-cadastrar-sec:hover { background-color: var(--bg-modal); }

    /* ── Lista de itens ───────────────────── */
    .itens-list {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }

    .item-card {
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-card);
        border-radius: 16px;
        padding: 14px 20px 14px 14px;
        display: flex;
        align-items: center;
        gap: 18px;
        cursor: pointer;
        transition: border-color 0.15s, background-color 0.15s;
    }

    .item-card:hover {
        border-color: var(--borda-foco);
        background-color: var(--bg-hover-linha);
    }

    .item-card:focus-visible {
        outline: 2px solid var(--borda-destaque);
        outline-offset: 2px;
    }

    .item-thumb {
        width: 82px;
        height: 82px;
        border-radius: 10px;
        background-color: var(--bg-campo-profundo);
        object-fit: cover;
        flex-shrink: 0;
        display: block;
        border: 1px solid var(--borda-sutil);
    }

    .item-thumb-placeholder {
        width: 82px;
        height: 82px;
        border-radius: 10px;
        background-color: var(--bg-campo-profundo);
        border: 1px solid var(--borda-sutil);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        color: var(--icone-vazio);
    }

    .item-info {
        flex: 1;
        min-width: 0;
    }

    .item-meta-top {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 4px;
    }

    .item-cat {
        font-size: 0.74rem;
        font-weight: 700;
        color: var(--texto-secundario);
        background-color: var(--bg-controle-alt);
        border: 1px solid var(--borda-sutil);
        padding: 2px 9px;
        border-radius: 999px;
    }

    .item-limite-tag {
        font-size: 0.74rem;
        color: var(--texto-auxiliar);
    }

    .item-nome {
        font-size: 1rem;
        font-weight: 700;
        color: var(--texto-principal);
        margin-bottom: 3px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .item-desc {
        font-size: 0.8rem;
        color: var(--texto-suave);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    /* Chips de estoque + ações */
    .item-right {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
        max-width: 68%;
    }

    .item-chips {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        flex-wrap: wrap;
        gap: 7px;
    }

    .stock-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 11px;
        border-radius: 9px;
        font-size: 0.78rem;
        font-weight: 700;
        white-space: nowrap;
        border: 1px solid transparent;
    }

    .stock-chip.disp {
        background-color: var(--bg-sucesso-badge);
        border-color: var(--borda-sucesso);
        color: var(--texto-sucesso);
    }

    .stock-chip.uso {
        background-color: var(--bg-info-badge);
        border-color: var(--borda-info);
        color: var(--texto-info);
    }

    .stock-chip.neutro {
        background-color: var(--bg-controle-alt);
        border-color: var(--borda-sutil);
        color: var(--texto-secundario);
    }

    .stock-help { position: relative; }

    .stock-help-text {
        position: absolute;
        z-index: 25;
        inset-inline-start: 0;
        bottom: calc(100% + 8px);
        width: max-content;
        max-width: min(245px, calc(100vw - 48px));
        padding: 9px 12px;
        border: 1px solid var(--borda-controle);
        border-radius: 10px;
        background: var(--bg-superficie);
        color: var(--texto-principal);
        box-shadow: var(--sombra-dropdown);
        font: inherit;
        font-size: .76rem;
        font-weight: 500;
        line-height: 1.42;
        text-transform: none;
        letter-spacing: normal;
        white-space: normal;
        opacity: 0;
        transform: translateY(4px);
        pointer-events: none;
        transition: opacity 0.15s ease, transform 0.15s ease;
    }

    .stock-chip .stock-help-text { inset-inline: auto 0; }
    .stock-help:hover > .stock-help-text {
        opacity: 1;
        transform: translateY(0);
    }

    .stock-chip.manut {
        background-color: var(--bg-alerta-badge);
        border-color: var(--borda-alerta);
        color: var(--texto-alerta);
    }

    .stock-chip.indisp {
        background-color: var(--bg-erro-card);
        border-color: var(--borda-erro);
        color: var(--texto-erro);
    }

    /* Menu de 3 risquinhos */
    .menu-wrap { position: relative; }

    .btn-menu {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        transition: background-color 0.15s;
    }

    .btn-menu:hover { background-color: var(--bg-controle-hover); }
    .btn-menu svg   { width: 17px; height: 17px; pointer-events: none; }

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
        z-index: 50;
    }

    .menu-dropdown.open { display: block; }

    .menu-item {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 12px 16px;
        background: none;
        border: none;
        border-bottom: 1px solid var(--borda-card);
        color: var(--texto-principal);
        font-size: 0.86rem;
        cursor: pointer;
        text-align: left;
        font-family: inherit;
        transition: background-color 0.15s;
    }

    .menu-item:last-child { border-bottom: none; }
    .menu-item:hover      { background-color: var(--bg-controle); }
    .menu-item svg        { width: 15px; height: 15px; flex-shrink: 0; color: var(--texto-suave); }
    .menu-item.sucesso    { color: var(--cor-sucesso); }
    .menu-item.sucesso svg { color: var(--cor-sucesso); }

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
       MODAL — EDITAR ITEM (REDESENHADO)
    ══════════════════════════════════════════ */
    body.modal-catalogo-aberto { overflow: hidden; }

    .modal-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background-color: var(--overlay-modal);
        z-index: 250;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    .modal-overlay.open { display: flex; }

    .modal-box {
        background-color: var(--bg-superficie-tabela);
        border: 1px solid var(--borda-padrao);
        border-radius: 22px;
        width: 100%;
        max-width: 660px;
        max-height: calc(100vh - 40px);
        max-height: calc(100dvh - 40px);
        overflow: hidden;
        display: flex;
        flex-direction: column;
    }

    .modal-box.compact {
        max-width: 460px;
        padding: 32px 34px;
    }

    .modal-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
        padding: 22px 26px 18px;
        border-bottom: 1px solid var(--borda-card);
        background-color: var(--bg-subpainel);
        flex-shrink: 0;
    }

    .modal-eyebrow {
        font-size: 0.76rem;
        color: var(--texto-suave);
        margin: 0 0 4px;
    }

    .modal-title {
        font-size: 1.35rem;
        font-weight: 800;
        color: var(--texto-principal);
        margin: 0;
    }

    .modal-close-x {
        width: 34px;
        height: 34px;
        border-radius: 10px;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-controle);
        color: var(--texto-secundario);
        font-size: 1.2rem;
        line-height: 1;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .modal-close-x:hover {
        color: var(--texto-principal);
        background-color: var(--bg-controle-hover);
    }

    .modal-form-wrap {
        display: flex;
        flex-direction: column;
        min-height: 0;
        flex: 1;
    }

    /* ── Chave de abas do modal (Características | Estoque) ── */
    .modal-tabs-bar {
        display: flex;
        justify-content: center;
        padding: 14px 26px;
        border-bottom: 1px solid var(--borda-card);
        background-color: var(--bg-subpainel);
        flex-shrink: 0;
    }

    .modal-tabs-switch {
        position: relative;
        isolation: isolate;
        display: inline-grid;
        grid-template-columns: repeat(2, minmax(150px, 1fr));
        padding: 4px;
        border: 1px solid var(--borda-controle);
        border-radius: 999px;
        background-color: var(--bg-controle);
        width: min(100%, 400px);
    }

    .modal-tabs-switch::before {
        content: '';
        position: absolute;
        z-index: -1;
        inset: 4px auto 4px 4px;
        width: calc((100% - 8px) / 2);
        border-radius: 999px;
        background-color: var(--bg-acao-primaria);
        transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .modal-tabs-switch[data-aba="estoque"]::before {
        transform: translateX(100%);
    }

    .modal-tabs-switch button {
        border: none;
        background: transparent;
        padding: 8px 16px;
        border-radius: 999px;
        color: var(--texto-secundario);
        font: inherit;
        font-size: 0.85rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        transition: color 180ms ease;
    }

    .modal-tabs-switch button[aria-selected="true"] {
        color: var(--texto-acao-primaria);
    }

    .modal-tabs-switch button:focus-visible {
        outline: 2px solid var(--texto-info-icone);
        outline-offset: 2px;
    }

    .modal-tab-panel[hidden] { display: none; }

    .modal-tab-panel:not([hidden]) {
        animation: modalTabEntrar 200ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    @keyframes modalTabEntrar {
        from { opacity: 0; transform: translateY(6px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    @media (prefers-reduced-motion: reduce) {
        .modal-tabs-switch::before,
        .modal-tab-panel:not([hidden]) { animation: none; transition: none; }
    }

    .modal-desc-meta {
        display: flex;
        justify-content: flex-end;
        margin-top: 5px;
    }

    .modal-desc-contador {
        font-size: 0.74rem;
        color: var(--texto-auxiliar);
        font-variant-numeric: tabular-nums;
    }

    .modal-body {
        padding: 22px 26px;
        overflow-y: auto;
        min-height: 0;
        overscroll-behavior: contain;
        scrollbar-width: thin;
        scrollbar-color: var(--borda-foco) var(--bg-superficie-tabela);
    }

    .modal-section + .modal-section {
        border-top: 1px solid var(--borda-padrao);
        margin-top: 22px;
        padding-top: 20px;
    }

    .modal-section-title {
        font-size: 0.74rem;
        font-weight: 700;
        color: var(--texto-secundario);
        text-transform: uppercase;
        letter-spacing: 0.06em;
        margin: 0 0 14px;
    }

    .modal-grid-2 {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px;
    }

    .modal-field {
        margin-bottom: 14px;
    }

    .modal-field:last-child { margin-bottom: 0; }

    .modal-label {
        display: block;
        font-size: 0.82rem;
        font-weight: 600;
        color: var(--texto-medio);
        margin-bottom: 6px;
    }

    .modal-input,
    .modal-select,
    .modal-textarea {
        width: 100%;
        padding: 10px 14px;
        background-color: var(--bg-subpainel);
        border: 1.5px solid var(--borda-padrao);
        border-radius: 10px;
        color: var(--texto-principal);
        font-size: 0.88rem;
        font-family: inherit;
        outline: none;
        transition: border-color 0.2s;
    }

    .modal-textarea {
        min-height: 88px;
        resize: none;
        line-height: 1.5;
    }

    .modal-input:focus,
    .modal-select:focus,
    .modal-textarea:focus { border-color: var(--borda-foco); }

    .modal-help {
        font-size: 0.75rem;
        color: var(--texto-auxiliar);
        margin-top: 4px;
    }

    .modal-hint-error {
        font-size: 0.78rem;
        color: var(--cor-erro-claro);
        margin-top: 4px;
        display: none;
    }

    /* ── Controle de estoque por unidade ── */
    .estoque-grid-3 {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 12px;
    }

    .estoque-box {
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
        border-top-width: 3px;
        border-radius: 12px;
        padding: 12px;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .estoque-box.disp   { border-top-color: var(--cor-sucesso-forte); }
    .estoque-box.manut  { border-top-color: var(--cor-alerta); }
    .estoque-box.indisp { border-top-color: var(--cor-erro); }

    .estoque-box-label {
        font-size: 0.78rem;
        font-weight: 700;
        color: var(--texto-medio);
    }

    .stepper {
        display: grid;
        grid-template-columns: 32px minmax(0, 1fr) 32px;
        gap: 6px;
        align-items: center;
    }

    .stepper button {
        height: 34px;
        border-radius: 8px;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-controle);
        color: var(--texto-principal);
        font-size: 1rem;
        font-weight: 700;
        cursor: pointer;
    }

    .stepper button:hover { background-color: var(--bg-controle-hover); }

    .stepper input {
        height: 34px;
        text-align: center;
        padding: 4px 6px;
        font-weight: 700;
        border-radius: 8px;
        background-color: var(--bg-campo);
        border: 1px solid var(--borda-padrao);
        color: var(--texto-principal);
        font-size: 0.92rem;
        width: 100%;
        -moz-appearance: textfield;
    }

    .stepper input::-webkit-outer-spin-button,
    .stepper input::-webkit-inner-spin-button { -webkit-appearance: none; }

    .btn-mover-disp {
        border: 1px solid var(--borda-sucesso);
        background-color: var(--bg-sucesso-sutil);
        color: var(--texto-sucesso);
        border-radius: 8px;
        padding: 6px 8px;
        font-size: 0.74rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        transition: filter 0.15s;
    }

    .btn-mover-disp:hover:not(:disabled) { filter: brightness(1.1); }
    .btn-mover-disp:disabled { opacity: 0.4; cursor: not-allowed; }

    .estoque-resumo-bar {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 8px;
        margin: 0 0 16px;
    }

    .estoque-resumo-metrica {
        display: grid;
        align-content: start;
        gap: 5px;
        min-width: 0;
        padding: 10px 12px;
        border: 1px solid var(--borda-sutil);
        border-radius: 11px;
        background: var(--bg-subpainel);
    }

    .estoque-resumo-metrica dt { color: var(--texto-secundario); font-size: .77rem; font-weight: 650; }
    .estoque-resumo-metrica dd { margin: 0; color: var(--texto-principal); font-size: 1.12rem; font-weight: 750; }
    .estoque-resumo-metrica.disponiveis { border-color: var(--borda-sucesso); background: var(--bg-sucesso-sutil); }
    .estoque-resumo-metrica.disponiveis dd { color: var(--texto-sucesso); }
    .estoque-resumo-metrica:last-child .stock-help-text,
    .estoque-box.indisp .stock-help-text { inset-inline: auto 0; }
    .modal-body .stock-help-text { top: calc(100% + 8px); bottom: auto; }

    /* ── Área de foto limpa ─────────────── */
    .foto-edit-wrap {
        display: flex;
        align-items: center;
        gap: 16px;
        padding: 14px;
        border-radius: 12px;
        border: 1px solid var(--borda-padrao);
        background-color: var(--bg-subpainel);
    }

    .foto-preview-box {
        width: 108px;
        height: 108px;
        border-radius: 10px;
        border: 1px solid var(--borda-card);
        background-color: var(--bg-campo-profundo);
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: hidden;
        flex-shrink: 0;
    }

    .foto-preview-box img {
        width: 100%;
        height: 100%;
        object-fit: contain;
        display: none;
    }

    .foto-preview-box span {
        color: var(--texto-auxiliar);
        font-size: 0.76rem;
        text-align: center;
        padding: 6px;
    }

    .foto-edit-controls {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .btn-escolher-foto {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        width: fit-content;
        padding: 9px 16px;
        border-radius: 10px;
        border: 1px solid var(--borda-controle);
        background-color: var(--bg-controle);
        color: var(--texto-principal);
        font-size: 0.84rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 0.15s;
    }

    .btn-escolher-foto:hover { background-color: var(--bg-controle-hover); }
    .foto-file-input { display: none; }

    .foto-file-name {
        font-size: 0.78rem;
        color: var(--texto-suave);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .modal-footer {
        display: flex;
        gap: 12px;
        justify-content: flex-end;
        padding: 16px 26px;
        border-top: 1px solid var(--borda-padrao);
        background-color: var(--bg-subpainel);
        flex-shrink: 0;
    }

    .btn-cancelar-modal {
        padding: 10px 22px;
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

    .btn-salvar {
        padding: 10px 26px;
        background-color: var(--bg-acao-primaria);
        border: none;
        border-radius: 10px;
        color: var(--texto-acao-primaria);
        font-size: 0.88rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        transition: background-color 0.15s;
    }

    .btn-salvar:hover { background-color: var(--bg-acao-primaria-hover); }

    /* ── Responsivo ───────────────────────── */
    @media (max-width: 900px) {
        .main { padding: 32px 20px 60px; }
        .estoque-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .toolbar-actions { margin-left: 0; width: 100%; }
        .item-card { flex-wrap: wrap; }
        .item-right { width: 100%; max-width: none; justify-content: space-between; }
        .item-chips { position: relative; justify-content: flex-start; }
        .stock-chip.stock-help { position: static; }
        .stock-chip .stock-help-text { inset-inline: 0 auto; }
    }

    @media (max-width: 600px) {
        .main { padding: 22px 14px 56px; }
        .page-title { font-size: clamp(1.7rem, 7vw, 2.2rem); }
        .estoque-kpis { gap: 10px; }
        .kpi-card { padding: 14px; }
        .kpi-num { font-size: 1.5rem; }
        .toolbar { gap: 10px; }
        .toolbar-select { flex: 1 1 calc(50% - 5px); min-width: 0; font-size: 0.84rem; padding: 10px 30px 10px 12px; }
        .toolbar-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .btn-cadastrar-sec, .btn-cadastrar { justify-content: center; padding: 11px 12px; font-size: 0.84rem; }
        .item-card { padding: 12px 14px; gap: 12px; }
        .item-thumb, .item-thumb-placeholder { width: 64px; height: 64px; }
        .item-nome { font-size: 0.94rem; }
        .stock-chip { padding: 5px 9px; font-size: 0.74rem; }
        .modal-overlay { padding: 12px; }
        .modal-head, .modal-tabs-bar, .modal-body, .modal-footer { padding-left: 18px; padding-right: 18px; }
        .modal-tabs-switch { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .modal-tabs-switch button { padding: 8px 10px; font-size: 0.8rem; }
        .modal-grid-2, .estoque-grid-3 { grid-template-columns: 1fr; }
        .estoque-resumo-bar { grid-template-columns: 1fr; }
        .foto-edit-wrap { flex-direction: column; align-items: stretch; }
        .foto-preview-box { width: 100%; height: 140px; }
    }
</style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="<?= htmlspecialchars($urlPainelInicial, ENT_QUOTES, 'UTF-8') ?>" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <div class="nav-actions">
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
                <?php if (($_SESSION['auth_user']['perfil'] ?? '') === 'laboratorista'): $notificacoesPerfil = './notificacao.php'; require __DIR__ . '/../includes/menu_notificacoes.php'; endif; ?>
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

<!-- ══════════════════ MODAL — EDITAR ITEM ══════════════════ -->
<div class="modal-overlay" id="modalEditar" role="dialog" aria-modal="true" aria-labelledby="modalEditarTitulo">
    <div class="modal-box">
        <div class="modal-head">
            <div>
                <p class="modal-eyebrow" id="editarEyebrow">Catálogo do laboratório</p>
                <h2 class="modal-title" id="modalEditarTitulo">Editar item</h2>
            </div>
            <button type="button" class="modal-close-x" onclick="fecharModalEditar()" aria-label="Fechar">×</button>
        </div>

        <form method="POST" action="./catalogo.php" id="formEditar" class="modal-form-wrap" enctype="multipart/form-data">
            <?= csrfCampoInput() ?>
            <input type="hidden" name="action" value="editar">
            <input type="hidden" name="id_comp" id="editarId" value="">
            <input type="hidden" name="versao_estoque" id="editarVersaoEstoque" value="">
            <input type="hidden" name="ret_q" value="<?= htmlspecialchars($busca) ?>">
            <input type="hidden" name="ret_cat" value="<?= $filtroCat > 0 ? (int) $filtroCat : '' ?>">
            <input type="hidden" name="ret_situacao" value="<?= htmlspecialchars($filtroSit) ?>">

            <div class="modal-tabs-bar">
                <div class="modal-tabs-switch" id="editarTabsSwitch" role="tablist" aria-label="Seções de edição do item" data-aba="caracteristicas">
                    <button
                        type="button"
                        role="tab"
                        id="tabEditarCaracteristicas"
                        aria-selected="true"
                        aria-controls="painelEditarCaracteristicas"
                        onclick="trocarAbaEditar('caracteristicas')"
                    >Características do item</button>
                    <button
                        type="button"
                        role="tab"
                        id="tabEditarEstoque"
                        aria-selected="false"
                        aria-controls="painelEditarEstoque"
                        onclick="trocarAbaEditar('estoque')"
                    >Estoque</button>
                </div>
            </div>

            <div class="modal-body">
                <!-- Aba 1: Características do item -->
                <div class="modal-tab-panel" id="painelEditarCaracteristicas" role="tabpanel" aria-labelledby="tabEditarCaracteristicas">
                    <section class="modal-section">
                        <h3 class="modal-section-title">Identificação e descrições</h3>

                        <div class="modal-grid-2 modal-field">
                            <div>
                                <label class="modal-label" for="editarNome">Nome do item *</label>
                                <input
                                    type="text"
                                    class="modal-input"
                                    id="editarNome"
                                    name="nome"
                                    maxlength="200"
                                    placeholder="Ex.: Placa Uno R3 + Cabo USB para Arduino"
                                >
                                <p class="modal-hint-error" id="editarNomeErro">Informe o nome do item.</p>
                            </div>
                            <div>
                                <label class="modal-label" for="editarCategoria">Categoria</label>
                                <select class="modal-select" id="editarCategoria" name="id_cat">
                                    <?php foreach ($categorias as $cat): ?>
                                        <option value="<?= (int) $cat['id_cat'] ?>"><?= htmlspecialchars($cat['nome']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="modal-field">
                            <label class="modal-label">Especificações técnicas</label>
                            <div
                                class="spec-editor"
                                data-spec-editor
                                data-max-linhas="<?= ESPECIFICACOES_MAX_LINHAS ?>"
                                data-max-caracteres="<?= ESPECIFICACAO_MAX_CARACTERES ?>"
                            >
                                <textarea id="editarEspecificacoes" name="especificacoes" hidden></textarea>
                            </div>
                            <p class="modal-hint-error" id="editarSpecErro"></p>
                        </div>

                        <div class="modal-field">
                            <label class="modal-label" for="editarDescricao">Descrição completa</label>
                            <textarea
                                class="modal-textarea"
                                id="editarDescricao"
                                name="descricao"
                                maxlength="<?= DESCRICAO_COMPLETA_MAX_CARACTERES ?>"
                                placeholder="Descreva o item de forma geral, para que serve e observações importantes..."
                                oninput="atualizarContadorDescricaoModal()"
                            ></textarea>
                            <div class="modal-desc-meta">
                                <span class="modal-desc-contador" id="editarDescricaoContador">0/<?= DESCRICAO_COMPLETA_MAX_CARACTERES ?></span>
                            </div>
                        </div>
                    </section>

                    <section class="modal-section">
                        <h3 class="modal-section-title">Foto do item</h3>
                        <div class="foto-edit-wrap">
                            <div class="foto-preview-box">
                                <img id="editarImagemPreview" src="" alt="Pré-visualização do componente">
                                <span id="editarImagemSemPreview">Sem foto atual</span>
                            </div>
                            <div class="foto-edit-controls">
                                <label for="editarImagem" class="btn-escolher-foto">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none"
                                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                        <polyline points="17 8 12 3 7 8"/>
                                        <line x1="12" y1="3" x2="12" y2="15"/>
                                    </svg>
                                    Escolher nova foto
                                </label>
                                <input
                                    type="file"
                                    class="foto-file-input"
                                    id="editarImagem"
                                    name="imagem"
                                    accept="image/jpeg,image/png,image/gif,image/webp"
                                    onchange="previewImagemEdicao(this)"
                                >
                                <span class="foto-file-name" id="editarImagemNome">Nenhum arquivo selecionado</span>
                                <span class="modal-help">Formatos aceitos: JPG, PNG, GIF ou WebP (até 5 MB).</span>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Aba 2: Estoque -->
                <div class="modal-tab-panel" id="painelEditarEstoque" role="tabpanel" aria-labelledby="tabEditarEstoque" hidden>
                    <section class="modal-section">
                        <h3 class="modal-section-title">Estoque por unidade</h3>

                        <dl class="estoque-resumo-bar">
                            <div class="estoque-resumo-metrica stock-help">
                                <dt>Boas no estoque</dt>
                                <dd id="editarQtdBoas">0</dd>
                                <?php $tooltipTag($descricoesTags['aptas']); ?>
                            </div>
                            <div class="estoque-resumo-metrica disponiveis stock-help">
                                <dt>Disponíveis</dt>
                                <dd id="editarEmprestavel">0</dd>
                                <?php $tooltipTag($descricoesTags['disponiveis']); ?>
                            </div>
                            <div class="estoque-resumo-metrica stock-help">
                                <dt>Emprestadas</dt>
                                <dd id="editarEmprestados">0</dd>
                                <?php $tooltipTag($descricoesTags['emprestados']); ?>
                            </div>
                        </dl>

                        <div class="estoque-grid-3">
                            <div class="estoque-box disp stock-help">
                                <label class="estoque-box-label" for="editarTotalEstoque">Total em estoque</label>
                                <?php $tooltipTag('Inclui as unidades boas, em manutenção e indisponíveis.'); ?>
                                <div class="stepper">
                                    <button type="button" onclick="ajustarCampoEstoque('editarTotalEstoque', -1)" aria-label="Diminuir total em estoque">−</button>
                                    <input type="number" id="editarTotalEstoque" name="qtd_total_estoque" min="0" max="2147483647" step="1" value="0" required oninput="atualizarResumoEstoqueModal()">
                                    <button type="button" onclick="ajustarCampoEstoque('editarTotalEstoque', 1)" aria-label="Aumentar total em estoque">+</button>
                                </div>
                            </div>

                            <div class="estoque-box manut stock-help">
                                <label class="estoque-box-label" for="editarQtdManutencao">Em manutenção</label>
                                <?php $tooltipTag($descricoesTags['manutencao']); ?>
                                <div class="stepper">
                                    <button type="button" onclick="ajustarCampoEstoque('editarQtdManutencao', -1)" aria-label="Diminuir em manutenção">−</button>
                                    <input type="number" id="editarQtdManutencao" name="qtd_manutencao" min="0" value="0" oninput="atualizarResumoEstoqueModal()">
                                    <button type="button" onclick="ajustarCampoEstoque('editarQtdManutencao', 1)" aria-label="Aumentar em manutenção">+</button>
                                </div>
                                <button type="button" class="btn-mover-disp" id="btnConsertarModal" onclick="moverParaDisponivel('editarQtdManutencao')">
                                    Consertar 1 → Disponível
                                </button>
                            </div>

                            <div class="estoque-box indisp stock-help">
                                <label class="estoque-box-label" for="editarQtdIndisponivel">Indisponíveis</label>
                                <?php $tooltipTag($descricoesTags['indisponiveis']); ?>
                                <div class="stepper">
                                    <button type="button" onclick="ajustarCampoEstoque('editarQtdIndisponivel', -1)" aria-label="Diminuir indisponíveis">−</button>
                                    <input type="number" id="editarQtdIndisponivel" name="qtd_indisponivel" min="0" value="0" oninput="atualizarResumoEstoqueModal()">
                                    <button type="button" onclick="ajustarCampoEstoque('editarQtdIndisponivel', 1)" aria-label="Aumentar indisponíveis">+</button>
                                </div>
                                <button type="button" class="btn-mover-disp" id="btnRecuperarModal" onclick="moverParaDisponivel('editarQtdIndisponivel')">
                                    Recuperar 1 → Disponível
                                </button>
                            </div>
                        </div>
                        <p class="modal-help" id="editarEstoqueErro" role="alert" style="color:var(--texto-erro)" hidden>A soma das unidades em manutenção e indisponíveis excede o total em estoque.</p>

                        <div class="modal-grid-2 modal-field">
                            <div>
                                <label class="modal-label" for="editarMaxUser">Máximo por usuário</label>
                                <input
                                    type="number"
                                    class="modal-input"
                                    id="editarMaxUser"
                                    name="qtd_max_user"
                                    min="0"
                                    value="1"
                                >
                                <p class="modal-help">Use 0 para não limitar por pedido.</p>
                            </div>
                            <div>
                                <label class="modal-label" for="editarNivelMinimo">Estoque mínimo protegido</label>
                                <input type="number" class="modal-input" id="editarNivelMinimo" name="nivel_minimo" min="0" value="0" oninput="atualizarResumoEstoqueModal()">
                                <p class="modal-help">Ficam guardadas no estoque e não entram nas disponíveis.</p>
                            </div>
                        </div>

                        <div class="modal-field">
                            <label class="modal-label" for="editarMotivoAjuste">Motivo da alteração (opcional)</label>
                            <input
                                type="text"
                                class="modal-input"
                                id="editarMotivoAjuste"
                                name="motivo_ajuste"
                                maxlength="180"
                                placeholder="Ex.: compra nova, placa reparada..."
                            >
                        </div>
                    </section>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-cancelar-modal" onclick="fecharModalEditar()">Cancelar</button>
                <button type="submit" class="btn-salvar">Salvar alterações</button>
            </div>
        </form>
    </div>
</div>

<!-- ══════════════════ MODAL — DELETAR ITEM ══════════════════ -->
<div class="modal-overlay" id="modalDeletar" role="dialog" aria-modal="true" aria-labelledby="modalDeletarTitulo">
    <div class="modal-box compact">
        <h2 class="modal-title" id="modalDeletarTitulo" style="margin-bottom:14px;">Deletar item</h2>
        <p style="color: var(--texto-suave); margin-bottom: 24px; line-height: 1.55;">
            Tem certeza que deseja remover <strong id="deletarNomeItem" style="color: var(--texto-principal);"></strong>? Essa ação não pode ser desfeita.
        </p>

        <form method="POST" action="./catalogo.php">
            <?= csrfCampoInput() ?>
            <input type="hidden" name="action" value="deletar">
            <input type="hidden" name="id_comp" id="deletarId" value="">
            <input type="hidden" name="ret_q" value="<?= htmlspecialchars($busca) ?>">
            <input type="hidden" name="ret_cat" value="<?= $filtroCat > 0 ? (int) $filtroCat : '' ?>">
            <input type="hidden" name="ret_situacao" value="<?= htmlspecialchars($filtroSit) ?>">

            <div style="display:flex;gap:12px;justify-content:flex-end;">
                <button type="button" class="btn-cancelar-modal" onclick="fecharModalDeletar()">Cancelar</button>
                <button type="submit" class="btn-salvar" style="background-color: var(--cor-erro-forte); color: #fff;">
                    Confirmar exclusão
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ══════════════════ CONTEÚDO ══════════════════ -->
<main class="main">

    <!-- Cabeçalho -->
    <div class="page-header">
        <h1 class="page-title">Gerenciar itens</h1>
        <a href="<?= htmlspecialchars($urlPainelInicial, ENT_QUOTES, 'UTF-8') ?>" class="btn-back" aria-label="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <?php if ($db_ok): ?>
    <!-- Faixa de resumo clicável -->
    <div class="estoque-kpis">
        <a href="./catalogo.php" class="kpi-card<?= $filtroSit === '' && $filtroCat === 0 && $busca === '' ? ' ativo' : '' ?>">
            <span class="kpi-label">Itens no catálogo</span>
            <span class="kpi-val"><?= (int) $resumoEstoque['itens'] ?></span>
        </a>
        <a href="./catalogo.php?situacao=disponivel<?= $filtroCat > 0 ? '&amp;cat=' . $filtroCat : '' ?><?= $busca !== '' ? '&amp;q=' . urlencode($busca) : '' ?>" class="kpi-card verde<?= $filtroSit === 'disponivel' ? ' ativo' : '' ?>">
            <span class="kpi-label">Unidades disponíveis</span>
            <span class="kpi-val"><?= (int) $resumoEstoque['disponiveis'] ?></span>
        </a>
        <a href="./catalogo.php?situacao=manutencao<?= $filtroCat > 0 ? '&amp;cat=' . $filtroCat : '' ?><?= $busca !== '' ? '&amp;q=' . urlencode($busca) : '' ?>" class="kpi-card amarelo<?= $filtroSit === 'manutencao' ? ' ativo' : '' ?>">
            <span class="kpi-label">Itens com manutenção</span>
            <span class="kpi-val"><?= (int) $resumoEstoque['manutencao'] ?></span>
        </a>
        <a href="./catalogo.php?situacao=indisponivel<?= $filtroCat > 0 ? '&amp;cat=' . $filtroCat : '' ?><?= $busca !== '' ? '&amp;q=' . urlencode($busca) : '' ?>" class="kpi-card vermelho<?= $filtroSit === 'indisponivel' ? ' ativo' : '' ?>">
            <span class="kpi-label">Itens indisponíveis</span>
            <span class="kpi-val"><?= (int) $resumoEstoque['itens_indisponiveis'] ?></span>
        </a>
    </div>
    <?php endif; ?>

    <!-- Toolbar -->
    <form method="GET" action="./catalogo.php">
        <div class="toolbar">
            <div class="search-wrap">
                <input
                    type="text"
                    name="q"
                    placeholder="Pesquisar por nome, categoria ou descrição..."
                    value="<?= htmlspecialchars($busca) ?>"
                    autocomplete="off"
                >
                <button type="submit" aria-label="Buscar">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="2.5"
                         stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
                    </svg>
                </button>
            </div>

            <select name="cat" class="filter-select" aria-label="Filtrar por categoria" onchange="this.form.submit()">
                <option value="">Todas categorias</option>
                <?php foreach ($categorias as $cat): ?>
                    <option value="<?= (int) $cat['id_cat'] ?>" <?= $filtroCat === (int) $cat['id_cat'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($cat['nome']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="situacao" class="filter-select" aria-label="Filtrar por situação" onchange="this.form.submit()">
                <option value="">Todas situações</option>
                <option value="disponivel" <?= $filtroSit === 'disponivel' ? 'selected' : '' ?>>Disponíveis</option>
                <option value="manutencao" <?= $filtroSit === 'manutencao' ? 'selected' : '' ?>>Com manutenção</option>
                <option value="indisponivel" <?= $filtroSit === 'indisponivel' ? 'selected' : '' ?>>Indisponíveis</option>
            </select>

            <?php if ($filtrosAtivos): ?>
                <a href="./catalogo.php" class="btn-limpar-filtros">Limpar</a>
            <?php endif; ?>

            <div class="toolbar-actions">
                <a href="./cadastrar_categoria.php" class="btn-cadastrar-sec">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="2.5"
                         stroke-linecap="round" stroke-linejoin="round">
                        <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                    </svg>
                    Categoria
                </a>
                <a href="./cadastrar_catalogo.php" class="btn-cadastrar">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="2.5"
                         stroke-linecap="round" stroke-linejoin="round">
                        <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                    </svg>
                    Cadastrar item
                </a>
            </div>
        </div>
    </form>

    <?php if ($cadastro === 'ok'): ?>
    <div style="background-color:var(--bg-sucesso-sutil);border:1px solid var(--borda-sucesso);border-radius:12px;padding:14px 20px;margin-bottom:22px;color:var(--texto-sucesso-claro);font-size:0.9rem;">
        Item cadastrado com sucesso e adicionado ao catálogo.
    </div>
    <?php endif; ?>

    <?php if ($feedback !== ''): ?>
    <div style="background-color:<?= $feedbackType === 'sucesso' ? 'var(--bg-sucesso-sutil)' : 'var(--bg-erro-sutil)' ?>;border:1px solid <?= $feedbackType === 'sucesso' ? 'var(--borda-sucesso)' : 'var(--borda-erro)' ?>;border-radius:12px;padding:14px 20px;margin-bottom:22px;color:<?= $feedbackType === 'sucesso' ? 'var(--texto-sucesso-claro)' : 'var(--texto-erro-claro)' ?>;font-size:0.9rem;">
        <?= htmlspecialchars($feedback) ?>
    </div>
    <?php endif; ?>

    <!-- Lista de itens -->
    <?php if (!$db_ok): ?>
    <div class="db-error">
        <h2>Banco de dados indisponível</h2>
        <p>Não foi possível carregar o catálogo. Verifique a conexão com o MySQL.</p>
    </div>

    <?php elseif (empty($itens)): ?>
    <p class="empty-state">
        <?= $filtrosAtivos ? 'Nenhum item encontrado para os filtros aplicados.' : 'Nenhum item cadastrado no catálogo ainda.' ?>
    </p>

    <?php else: ?>
    <div class="itens-list">
        <?php foreach ($itens as $item):
            $qtdDisp   = (int) ($item['qtd_disponivel'] ?? 0);
            $qtdManut  = (int) ($item['qtd_manutencao'] ?? 0);
            $qtdIndisp = (int) ($item['qtd_indisponivel'] ?? 0);
            $qtdRes    = (int) ($item['reservados'] ?? 0);
            $qtdEmp    = (int) ($item['emprestados'] ?? 0);
            $qtdEmpTotal = $qtdEmp + $qtdRes;
            $qtdMax    = (int) ($item['qtd_max_user'] ?? 1);
            $minimo = max(0, (int) $item['nivel_minimo']);
            $emprestavel = estoqueEmprestavel($item);
            $totalEmEstoque = $qtdDisp + $qtdManut + $qtdIndisp;
            $descLinha = resumoDescricaoComponente($item['descricao'] ?? '', $item['especificacoes'] ?? '');

            $tipEstoque = $totalEmEstoque . ($totalEmEstoque === 1 ? ' unidade no laboratório' : ' unidades no laboratório');

            if ($emprestavel > 0) {
                $tipDisponiveis = $emprestavel . ($emprestavel === 1
                    ? ' unidade liberada para novos pedidos agora.'
                    : ' unidades liberadas para novos pedidos agora.');
            } else {
                $tipDisponiveis = ($qtdDisp > 0 && $minimo >= $qtdDisp)
                    ? 'Bloqueado para novos pedidos porque atingiu o estoque mínimo protegido.'
                    : $descricoesTags['sem_disponivel'];
            }

            if ($qtdEmp > 0 && $qtdRes > 0) {
                $tipEmprestados = 'Em pedidos ativos: ' . $qtdEmp . ' já com estudantes e ' . $qtdRes . ' aprovadas aguardando retirada.';
            } elseif ($qtdRes > 0) {
                $tipEmprestados = 'Já descontadas do estoque para pedidos aprovados aguardando retirada no laboratório.';
            } else {
                $tipEmprestados = 'Retiradas por estudantes em pedidos ativos aguardando devolução.';
            }

            $dadosJson = htmlspecialchars(json_encode([
                'id_comp' => (int) $item['id_comp'],
                'id_cat' => (int) $item['id_cat'],
                'cat_nome' => (string) $item['cat_nome'],
                'nome' => (string) $item['nome'],
                'descricao' => (string) ($item['descricao'] ?? ''),
                'especificacoes' => (string) ($item['especificacoes'] ?? ''),
                'qtd_disponivel' => $qtdDisp,
                'qtd_manutencao' => $qtdManut,
                'qtd_indisponivel' => $qtdIndisp,
                'qtd_max_user' => $qtdMax,
                'nivel_minimo' => $minimo,
                'versao_estoque' => estoqueVersaoEdicao($item),
                'reservados' => $qtdRes,
                'emprestados' => $qtdEmpTotal,
                'imagem_url' => resolverUrlImagem($item['imagem_url'] ?? ''),
            ], JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES);
            $itemThumbUrl = resolverUrlImagem($item['imagem_url'] ?? '');
        ?>
        <div
            class="item-card"
            role="button"
            tabindex="0"
            aria-label="Editar <?= htmlspecialchars($item['nome']) ?>"
            data-item="<?= $dadosJson ?>"
        >
            <!-- Thumbnail -->
            <?php if ($itemThumbUrl !== ''): ?>
                <img
                    class="item-thumb"
                    src="<?= htmlspecialchars($itemThumbUrl) ?>"
                    alt="<?= htmlspecialchars($item['nome']) ?>"
                    onerror="this.style.display='none';this.nextElementSibling.style.display='flex';"
                >
                <div class="item-thumb-placeholder" style="display:none;">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1" width="32" height="32">
                        <rect x="7" y="7" width="10" height="10" rx="1"/>
                        <path d="M9 7V4M12 7V4M15 7V4M9 20v-3M12 20v-3M15 20v-3
                                 M4 9h3M4 12h3M4 15h3M17 9h3M17 12h3M17 15h3"/>
                    </svg>
                </div>
            <?php else: ?>
                <div class="item-thumb-placeholder">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1" width="32" height="32">
                        <rect x="7" y="7" width="10" height="10" rx="1"/>
                        <path d="M9 7V4M12 7V4M15 7V4M9 20v-3M12 20v-3M15 20v-3
                                 M4 9h3M4 12h3M4 15h3M17 9h3M17 12h3M17 15h3"/>
                    </svg>
                </div>
            <?php endif; ?>

            <!-- Info -->
            <div class="item-info">
                <div class="item-meta-top">
                    <span class="item-cat stock-help">
                        <?= htmlspecialchars($item['cat_nome']) ?>
                        <?php $tooltipTag($descricoesTags['categoria']); ?>
                    </span>
                    <span class="item-limite-tag stock-help">
                        <?= $qtdMax > 0 ? 'Máx. ' . $qtdMax . '/usuário' : 'Sem limite por usuário' ?>
                        <?php $tooltipTag($qtdMax > 0 ? $descricoesTags['limite_com'] : $descricoesTags['limite_sem']); ?>
                    </span>
                </div>
                <p class="item-nome"><?= htmlspecialchars($item['nome']) ?></p>
                <?php if ($descLinha !== ''): ?>
                    <p class="item-desc"><?= htmlspecialchars($descLinha) ?></p>
                <?php endif; ?>
            </div>

            <!-- Direita: chips de estoque + menu -->
            <div class="item-right">
                <div class="item-chips">
                    <span class="stock-chip neutro stock-help">
                        <?= $totalEmEstoque ?> em estoque
                        <?php $tooltipTag($tipEstoque); ?>
                    </span>
                    <?php if ($emprestavel > 0): ?>
                        <span class="stock-chip disp stock-help">
                            <?= $emprestavel ?> <?= $emprestavel === 1 ? 'disponível' : 'disponíveis' ?>
                            <?php $tooltipTag($tipDisponiveis); ?>
                        </span>
                    <?php else: ?>
                        <span class="stock-chip indisp stock-help">
                            Indisponível
                            <?php $tooltipTag($tipDisponiveis); ?>
                        </span>
                    <?php endif; ?>

                    <?php if ($qtdEmpTotal > 0): ?>
                        <span class="stock-chip uso stock-help">
                            <?= $qtdEmpTotal ?> <?= $qtdEmpTotal === 1 ? 'emprestado' : 'emprestados' ?>
                            <?php $tooltipTag($tipEmprestados); ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($qtdManut > 0): ?>
                        <span class="stock-chip manut stock-help">
                            <?= $qtdManut ?> em manutenção
                            <?php $tooltipTag($descricoesTags['manutencao']); ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($qtdIndisp > 0): ?>
                        <span class="stock-chip indisp stock-help">
                            <?= $qtdIndisp ?> <?= $qtdIndisp === 1 ? 'indisponível' : 'indisponíveis' ?>
                            <?php $tooltipTag($descricoesTags['indisponiveis']); ?>
                        </span>
                    <?php endif; ?>
                </div>

                <!-- Menu de 3 risquinhos -->
                <div class="menu-wrap" id="wrap-<?= (int) $item['id_comp'] ?>">
                    <button
                        type="button"
                        class="btn-menu"
                        onclick="toggleMenu(<?= (int) $item['id_comp'] ?>, event)"
                        aria-label="Ações do item"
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

                    <div class="menu-dropdown" id="menu-<?= (int) $item['id_comp'] ?>">
                        <button
                            type="button"
                            class="menu-item"
                            onclick="abrirModalEditarCard(this.closest('.item-card'))"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                                <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                            </svg>
                            Editar item
                        </button>

                        <?php if ($qtdManut > 0): ?>
                        <form method="POST" action="./catalogo.php" style="margin:0;">
                            <?= csrfCampoInput() ?>
                            <input type="hidden" name="action" value="consertar_manutencao">
                            <input type="hidden" name="id_comp" value="<?= (int) $item['id_comp'] ?>">
                            <input type="hidden" name="ret_q" value="<?= htmlspecialchars($busca) ?>">
                            <input type="hidden" name="ret_cat" value="<?= $filtroCat > 0 ? (int) $filtroCat : '' ?>">
                            <input type="hidden" name="ret_situacao" value="<?= htmlspecialchars($filtroSit) ?>">
                            <button type="submit" class="menu-item sucesso">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="20 6 9 17 4 12"/>
                                </svg>
                                Consertar 1 un. de manutenção
                            </button>
                        </form>
                        <?php endif; ?>

                        <button
                            type="button"
                            class="menu-item"
                            onclick="abrirModalDeletar(<?= (int) $item['id_comp'] ?>, <?= htmlspecialchars(json_encode($item['nome']), ENT_QUOTES) ?>)"
                            style="color: var(--cor-erro-claro);"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                 style="color: var(--cor-erro-claro);">
                                <polyline points="3 6 5 6 21 6"/>
                                <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                                <path d="M10 11v6"/><path d="M14 11v6"/>
                                <path d="M9 6V4h6v2"/>
                            </svg>
                            Deletar item
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</main>

<script>
    /* ── User dropdown ───────────────────── */
    function toggleUserDropdown() {
        document.getElementById('navUser').classList.toggle('open');
    }

    document.addEventListener('click', function (e) {
        const navUser = document.getElementById('navUser');
        if (navUser && !navUser.contains(e.target)) navUser.classList.remove('open');
    });

    /* ── Menus de 3 risquinhos ───────────── */
    let menuAberto = null;

    function toggleMenu(id, e) {
        e.stopPropagation();
        const menu = document.getElementById('menu-' + id);
        if (!menu) return;

        const jaAberto = menu.classList.contains('open');
        if (menuAberto && menuAberto !== menu) {
            menuAberto.classList.remove('open');
        }
        menu.classList.toggle('open', !jaAberto);
        menuAberto = jaAberto ? null : menu;
    }

    document.addEventListener('click', function () {
        document.querySelectorAll('.menu-dropdown.open')
                .forEach(function (el) { el.classList.remove('open'); });
        menuAberto = null;
    });

    /* ── Clique direto no card abre o modal de edição ── */
    document.querySelectorAll('.item-card[data-item]').forEach(function (card) {
        card.addEventListener('click', function (e) {
            if (e.target.closest('button, a, form, input, select, .menu-wrap')) return;
            abrirModalEditarCard(card);
        });
        card.addEventListener('keydown', function (e) {
            if (e.target !== card) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                abrirModalEditarCard(card);
            }
        });
    });

    /* ── Modal de edição redesenhado ─────── */
    let modalEmprestados = 0;

    function quantidadeEstoque(id) {
        return Math.max(0, Number(document.getElementById(id).value) || 0);
    }

    function atualizarResumoEstoqueModal() {
        const total = quantidadeEstoque('editarTotalEstoque');
        const manut = quantidadeEstoque('editarQtdManutencao');
        const indisp = quantidadeEstoque('editarQtdIndisponivel');
        const minimo = quantidadeEstoque('editarNivelMinimo');
        const aptas = Math.max(0, total - manut - indisp);
        const limitePorCondicao = 2147483647;
        const campoTotal = document.getElementById('editarTotalEstoque');
        campoTotal.min = String(manut + indisp);
        campoTotal.max = String(manut + indisp + limitePorCondicao);
        document.getElementById('editarQtdManutencao').max = String(Math.max(0, Math.min(limitePorCondicao, total - indisp)));
        document.getElementById('editarQtdIndisponivel').max = String(Math.max(0, Math.min(limitePorCondicao, total - manut)));
        document.getElementById('editarEstoqueErro').hidden = manut + indisp <= total;
        document.getElementById('editarEmprestados').textContent = String(modalEmprestados);
        document.getElementById('editarQtdBoas').textContent = String(aptas);
        document.getElementById('editarEmprestavel').textContent = String(Math.max(0, aptas - minimo));
        document.getElementById('btnConsertarModal').disabled = manut <= 0;
        document.getElementById('btnRecuperarModal').disabled = indisp <= 0;
    }

    function ajustarCampoEstoque(inputId, delta) {
        const el = document.getElementById(inputId);
        if (!el) return;
        const novo = quantidadeEstoque(inputId) + delta;
        if (novo < Number(el.min) || (el.max !== '' && novo > Number(el.max))) return;
        el.value = String(novo);
        atualizarResumoEstoqueModal();
    }

    function moverParaDisponivel(origemId) {
        ajustarCampoEstoque(origemId, -1);
    }

    const MAX_SPEC_LINHAS = <?= ESPECIFICACOES_MAX_LINHAS ?>;
    const MAX_SPEC_CHARS = <?= ESPECIFICACAO_MAX_CARACTERES ?>;
    const MAX_DESC_CHARS = <?= DESCRICAO_COMPLETA_MAX_CARACTERES ?>;

    function trocarAbaEditar(aba) {
        const destino = aba === 'estoque' ? 'estoque' : 'caracteristicas';
        const sw = document.getElementById('editarTabsSwitch');
        const tabCar = document.getElementById('tabEditarCaracteristicas');
        const tabEst = document.getElementById('tabEditarEstoque');
        const painelCar = document.getElementById('painelEditarCaracteristicas');
        const painelEst = document.getElementById('painelEditarEstoque');
        if (sw) sw.dataset.aba = destino;
        if (tabCar) tabCar.setAttribute('aria-selected', destino === 'caracteristicas' ? 'true' : 'false');
        if (tabEst) tabEst.setAttribute('aria-selected', destino === 'estoque' ? 'true' : 'false');
        if (painelCar) painelCar.hidden = destino !== 'caracteristicas';
        if (painelEst) painelEst.hidden = destino !== 'estoque';
        const body = document.querySelector('#modalEditar .modal-body');
        if (body) body.scrollTop = 0;
    }

    document.getElementById('editarTabsSwitch')?.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
            e.preventDefault();
            const atual = this.dataset.aba === 'estoque' ? 'caracteristicas' : 'estoque';
            trocarAbaEditar(atual);
            document.getElementById(atual === 'estoque' ? 'tabEditarEstoque' : 'tabEditarCaracteristicas')?.focus();
        }
    });

    function atualizarContadorDescricaoModal() {
        const campo = document.getElementById('editarDescricao');
        const contador = document.getElementById('editarDescricaoContador');
        if (campo && contador) {
            contador.textContent = campo.value.length + '/' + MAX_DESC_CHARS;
        }
    }

    function abrirModalEditarCard(card) {
        if (!card) return;
        const d = JSON.parse(card.getAttribute('data-item') || '{}');
        document.querySelectorAll('.menu-dropdown.open')
                .forEach(function (el) { el.classList.remove('open'); });

        document.getElementById('editarId').value = String(d.id_comp || '');
        document.getElementById('editarVersaoEstoque').value = d.versao_estoque || '';
        document.getElementById('editarEyebrow').textContent = d.cat_nome ? `Categoria: ${d.cat_nome}` : 'Catálogo do laboratório';
        document.getElementById('editarNome').value = d.nome || '';
        document.getElementById('editarCategoria').value = String(d.id_cat || '');
        document.getElementById('editarMaxUser').value = String(d.qtd_max_user != null ? d.qtd_max_user : 1);

        const specCampo = document.getElementById('editarEspecificacoes');
        specCampo.value = d.especificacoes || '';
        specCampo.dispatchEvent(new Event('especificacoes:sincronizar'));

        document.getElementById('editarDescricao').value = d.descricao || '';
        atualizarContadorDescricaoModal();
        document.getElementById('editarTotalEstoque').value = String(Number(d.qtd_disponivel || 0) + Number(d.qtd_manutencao || 0) + Number(d.qtd_indisponivel || 0));
        document.getElementById('editarQtdManutencao').value = String(d.qtd_manutencao != null ? d.qtd_manutencao : 0);
        document.getElementById('editarQtdIndisponivel').value = String(d.qtd_indisponivel != null ? d.qtd_indisponivel : 0);
        document.getElementById('editarMotivoAjuste').value = '';

        document.getElementById('editarNivelMinimo').value = String(d.nivel_minimo || 0);

        modalEmprestados = Number(d.emprestados || 0);
        atualizarResumoEstoqueModal();

        document.getElementById('editarImagem').value = '';
        document.getElementById('editarImagemNome').textContent = 'Nenhum arquivo selecionado';
        const previewImg = document.getElementById('editarImagemPreview');
        const previewText = document.getElementById('editarImagemSemPreview');
        if (d.imagem_url) {
            previewImg.src = d.imagem_url;
            previewImg.style.display = 'block';
            previewText.style.display = 'none';
        } else {
            previewImg.src = '';
            previewImg.style.display = 'none';
            previewText.style.display = 'block';
        }

        document.getElementById('editarNomeErro').style.display = 'none';
        const specErroEl = document.getElementById('editarSpecErro');
        if (specErroEl) { specErroEl.textContent = ''; specErroEl.style.display = 'none'; }
        trocarAbaEditar('caracteristicas');
        const modal = document.getElementById('modalEditar');
        modal.classList.add('open');
        modal.querySelector('.modal-body').scrollTop = 0;
        document.body.classList.add('modal-catalogo-aberto');
        setTimeout(function () { document.getElementById('editarNome').focus(); }, 80);
    }

    function previewImagemEdicao(input) {
        const nomeEl = document.getElementById('editarImagemNome');
        if (!input.files || !input.files[0]) {
            nomeEl.textContent = 'Nenhum arquivo selecionado';
            return;
        }
        const file = input.files[0];
        nomeEl.textContent = file.name;
        const reader = new FileReader();
        reader.onload = function (e) {
            const previewImg = document.getElementById('editarImagemPreview');
            const previewText = document.getElementById('editarImagemSemPreview');
            previewImg.src = e.target.result;
            previewImg.style.display = 'block';
            previewText.style.display = 'none';
        };
        reader.readAsDataURL(file);
    }

    function fecharModalEditar() {
        document.getElementById('modalEditar').classList.remove('open');
        document.body.classList.remove('modal-catalogo-aberto');
    }

    function abrirModalDeletar(id, nome) {
        document.querySelectorAll('.menu-dropdown.open')
                .forEach(function (el) { el.classList.remove('open'); });
        document.getElementById('deletarId').value = id;
        document.getElementById('deletarNomeItem').textContent = nome;
        document.getElementById('modalDeletar').classList.add('open');
        document.body.classList.add('modal-catalogo-aberto');
    }

    function fecharModalDeletar() {
        document.getElementById('modalDeletar').classList.remove('open');
        document.body.classList.remove('modal-catalogo-aberto');
    }

    document.getElementById('modalEditar').addEventListener('click', function (e) {
        if (e.target === this) fecharModalEditar();
    });

    document.getElementById('modalDeletar').addEventListener('click', function (e) {
        if (e.target === this) fecharModalDeletar();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            fecharModalEditar();
            fecharModalDeletar();
        }
    });

    document.getElementById('formEditar').addEventListener('invalid', function (e) {
        if (e.target.closest('#painelEditarEstoque')) trocarAbaEditar('estoque');
    }, true);

    document.getElementById('formEditar').addEventListener('submit', function (e) {
        const nome = document.getElementById('editarNome').value.trim();
        const erroEl = document.getElementById('editarNomeErro');
        const specErroEl = document.getElementById('editarSpecErro');
        const specLinhas = (document.getElementById('editarEspecificacoes').value || '')
            .split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean);

        if (nome === '') {
            e.preventDefault();
            trocarAbaEditar('caracteristicas');
            erroEl.style.display = 'block';
            document.getElementById('editarNome').focus();
            return;
        }
        erroEl.style.display = 'none';

        let erroSpec = '';
        if (specLinhas.length > MAX_SPEC_LINHAS) {
            erroSpec = 'Especificações técnicas aceitam no máximo ' + MAX_SPEC_LINHAS + ' linhas.';
        } else {
            for (let i = 0; i < specLinhas.length; i++) {
                if (specLinhas[i].length > MAX_SPEC_CHARS) {
                    erroSpec = 'A linha ' + (i + 1) + ' das especificações técnicas deve ter no máximo ' + MAX_SPEC_CHARS + ' caracteres.';
                    break;
                }
            }
        }
        if (erroSpec !== '') {
            e.preventDefault();
            trocarAbaEditar('caracteristicas');
            specErroEl.textContent = erroSpec;
            specErroEl.style.display = 'block';
            return;
        }
        specErroEl.textContent = '';
        specErroEl.style.display = 'none';
    });
</script>
<script src="<?= htmlspecialchars($basePath . '/assets/js/especificacoes-editor.js?v=1', ENT_QUOTES, 'UTF-8') ?>"></script>

</body>
</html>
