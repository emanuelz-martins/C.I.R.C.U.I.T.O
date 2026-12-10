<?php
declare(strict_types=1);
require_once __DIR__ . '/retencao_historicos.php';

const AUDITORIA_ADMIN_POR_PAGINA = 20;

const AUDITORIA_ADMIN_FILTROS = [
    'todos' => 'Todos',
    'alteracoes' => 'Alterações',
    'usuarios' => 'Usuários',
    'relatorios' => 'Relatórios',
    'conta' => 'Conta',
    'navegador' => 'Navegador',
];

const AUDITORIA_ADMIN_GRUPOS = [
    'usuarios' => [
        'alterar_perfil',
        'bloquear_usuario',
        'desbloquear_usuario',
        'banir_usuario',
        'desbanir_usuario',
        'enviar_aviso',
        'editar_usuario',
        'remover_usuario',
    ],
    'relatorios' => [
        'relatorio_consultado',
        'relatorio_marcado_como_visto',
        'relatorio_arquivado',
        'relatorio_desarquivado',
        'relatorio_exportado',
        'relatorio_gerado',
        'relatorio_enviado',
        'relatorio_excluido',
    ],
    'conta' => [
        'perfil_atualizado',
        'perfil_foto_atualizada',
        'email_confirmado',
    ],
];

/** Eventos de navegação/consulta de lista/fixação que pertencem somente ao histórico do navegador (não exibidos no BD). */
const AUDITORIA_ADMIN_OCULTOS_BD = [
    'relatorio_listado',
    'visualizacao_iniciada',
    'fixar_usuario',
    'desafixar_usuario',
];

const AUDITORIA_ADMIN_CONSULTAS = [
    'relatorio_listado',
    'relatorio_consultado',
    'visualizacao_iniciada',
    'fixar_usuario',
    'desafixar_usuario',
];

/** Registra uma ação do administrador em Log_Auditoria sem interromper o fluxo principal em caso de erro. */
function registrarAuditoriaAdmin(
    PDO $pdo,
    int $adminId,
    string $acao,
    ?string $tabela = null,
    array $detalhes = []
): void {
    if ($adminId <= 0 || trim($acao) === '') {
        return;
    }

    try {
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
        $json = empty($detalhes)
            ? null
            : json_encode($detalhes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $pdo->prepare(
            'INSERT INTO Log_Auditoria (id_user, origem_ip, acao, tabela_afetada, detalhes_json)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$adminId, $ip, $acao, $tabela, $json]);
    } catch (Throwable $erro) {
        error_log('Auditoria admin (' . $acao . '): ' . $erro::class . ' (' . $erro->getCode() . ')');
    }
}

/** Registra auditoria apenas quando a sessão atual pertence a um administrador. */
function registrarAuditoriaSeAdmin(
    PDO $pdo,
    string $acao,
    ?string $tabela = null,
    array $detalhes = []
): void {
    if (($_SESSION['auth_user']['perfil'] ?? '') !== 'admin') {
        return;
    }
    $adminId = (int) ($_SESSION['auth_user']['id'] ?? 0);
    if ($adminId <= 0) {
        return;
    }
    registrarAuditoriaAdmin($pdo, $adminId, $acao, $tabela, $detalhes);
}

function auditoriaRotuloPerfil(string $perfil): string
{
    return match ($perfil) {
        'admin' => 'Administrador',
        'laboratorista' => 'Laboratorista',
        'estudante' => 'Aluno',
        default => $perfil !== '' ? ucfirst($perfil) : 'Usuário',
    };
}

function auditoriaRotuloListaRelatorio(string $lista): string
{
    return match ($lista) {
        'recebidos' => 'recebidos',
        'arquivados' => 'arquivados',
        'historico' => 'histórico gerencial',
        default => $lista !== '' ? $lista : 'relatórios',
    };
}

function auditoriaRotuloTipoRelatorio(string $tipo): string
{
    return match ($tipo) {
        'estoque' => 'estoque',
        'emprestimos' => 'empréstimos',
        'gerencial' => 'gerencial',
        default => $tipo,
    };
}

function auditoriaFormatarDataHora(?string $raw): string
{
    $raw = trim((string) $raw);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($raw, new DateTimeZone('America/Sao_Paulo'));
        return $dt->format('d/m/Y \à\s H:i');
    } catch (Throwable) {
        return $raw;
    }
}

function formatarEventoAuditoriaAdmin(array $row, array $mapaUsuarios = []): array
{
    $acao = (string) ($row['acao'] ?? '');
    $detalhes = [];
    if (!empty($row['detalhes_json']) && is_string($row['detalhes_json'])) {
        $dec = json_decode($row['detalhes_json'], true);
        if (is_array($dec)) {
            $detalhes = $dec;
        }
    }

    $idAlvo = isset($detalhes['id_usuario']) ? (int) $detalhes['id_usuario'] : 0;
    $nomeAlvo = trim((string) ($detalhes['nome_usuario'] ?? ''));
    if ($nomeAlvo === '' && $idAlvo > 0 && isset($mapaUsuarios[$idAlvo])) {
        $nomeAlvo = $mapaUsuarios[$idAlvo];
    }
    if ($nomeAlvo === '' && $idAlvo > 0) {
        $nomeAlvo = 'Usuário #' . $idAlvo;
    }

    $titulo = '';
    $descricao = '';
    $categoria = 'Sistema';
    $tom = 'neutro';

    switch ($acao) {
        case 'alterar_limite_pedidos':
            $categoria = 'Configuração';
            $tom = 'info';
            $titulo = 'Alterou limite de pedidos ativos';
            $ant = isset($detalhes['limite_anterior']) ? (int) $detalhes['limite_anterior'] : null;
            $novo = isset($detalhes['limite_novo']) ? (int) $detalhes['limite_novo'] : null;
            if ($ant !== null && $novo !== null && $ant !== $novo) {
                $descricao = sprintf('De %d para %d pedido(s) ativo(s) por estudante.', $ant, $novo);
            } elseif ($novo !== null) {
                $descricao = sprintf('Definido para %d pedido(s) ativo(s) por estudante.', $novo);
            }
            break;

        case 'alterar_perfil':
            $categoria = 'Usuários';
            $tom = 'info';
            $titulo = 'Alterou perfil de acesso';
            $ant = auditoriaRotuloPerfil((string) ($detalhes['perfil_anterior'] ?? ''));
            $novo = auditoriaRotuloPerfil((string) ($detalhes['perfil_novo'] ?? ''));
            $descricao = $nomeAlvo !== ''
                ? sprintf('%s: %s → %s.', $nomeAlvo, $ant, $novo)
                : sprintf('%s → %s.', $ant, $novo);
            break;

        case 'bloquear_usuario':
            $categoria = 'Usuários';
            $tom = 'alerta';
            $titulo = 'Bloqueou usuário';
            $motivo = trim((string) ($detalhes['motivo'] ?? ''));
            $descricao = $nomeAlvo !== '' ? $nomeAlvo : 'Conta bloqueada manualmente';
            if ($motivo !== '') {
                $descricao .= ' — Motivo: ' . $motivo;
            }
            break;

        case 'desbloquear_usuario':
            $categoria = 'Usuários';
            $tom = 'sucesso';
            $titulo = 'Removeu bloqueio de usuário';
            $descricao = $nomeAlvo !== '' ? $nomeAlvo : 'Bloqueio manual removido.';
            break;

        case 'banir_usuario':
            $categoria = 'Usuários';
            $tom = 'erro';
            $titulo = 'Baniu usuário';
            $descricao = $nomeAlvo !== '' ? $nomeAlvo : 'Conta banida do sistema.';
            break;

        case 'desbanir_usuario':
            $categoria = 'Usuários';
            $tom = 'sucesso';
            $titulo = 'Removeu banimento de usuário';
            $descricao = $nomeAlvo !== '' ? $nomeAlvo : 'Banimento removido.';
            break;

        case 'enviar_aviso':
            $categoria = 'Usuários';
            $tom = 'info';
            $titulo = 'Enviou aviso a usuário';
            $titAviso = trim((string) ($detalhes['titulo'] ?? ''));
            $partes = [];
            if ($nomeAlvo !== '') {
                $partes[] = 'Para: ' . $nomeAlvo;
            }
            if ($titAviso !== '') {
                $partes[] = 'Assunto: ' . $titAviso;
            }
            $descricao = implode(' · ', $partes);
            break;

        case 'editar_usuario':
            $categoria = 'Usuários';
            $tom = 'info';
            $titulo = 'Editou dados de usuário';
            $campos = is_array($detalhes['campos'] ?? null) ? array_filter($detalhes['campos'], 'is_string') : [];
            $descricao = $nomeAlvo !== '' ? $nomeAlvo : 'Cadastro atualizado';
            if (!empty($campos)) {
                $descricao .= ' (' . implode(', ', $campos) . ')';
            }
            break;

        case 'remover_usuario':
            $categoria = 'Usuários';
            $tom = 'erro';
            $titulo = empty($detalhes['exclusao_total']) ? 'Removeu usuário' : 'Excluiu dados da conta';
            $descricao = 'Usuário #' . (int) ($detalhes['id_usuario'] ?? 0);
            break;

        case 'fixar_usuario':
            $categoria = 'Usuários';
            $tom = 'neutro';
            $titulo = 'Fixou usuário na lista';
            $descricao = $nomeAlvo;
            break;

        case 'desafixar_usuario':
            $categoria = 'Usuários';
            $tom = 'neutro';
            $titulo = 'Desafixou usuário da lista';
            $descricao = $nomeAlvo;
            break;

        case 'categoria_item_criada':
            $categoria = 'Categorias';
            $tom = 'sucesso';
            $titulo = 'Cadastrou categoria de itens';
            $descricao = trim((string) ($detalhes['nome'] ?? ''));
            break;

        case 'categoria_item_editada':
            $categoria = 'Categorias';
            $tom = 'info';
            $titulo = 'Editou categoria de itens';
            $ant = trim((string) ($detalhes['nome_anterior'] ?? ''));
            $novo = trim((string) ($detalhes['nome'] ?? ''));
            $descricao = ($ant !== '' && $novo !== '' && $ant !== $novo)
                ? sprintf('%s → %s', $ant, $novo)
                : $novo;
            break;

        case 'categoria_item_excluida':
            $categoria = 'Categorias';
            $tom = 'erro';
            $titulo = 'Excluiu categoria de itens';
            $descricao = trim((string) ($detalhes['nome'] ?? ''));
            break;

        case 'turma_criada':
            $categoria = 'Turmas';
            $tom = 'sucesso';
            $titulo = 'Cadastrou turma';
            $descricao = trim((string) ($detalhes['nome'] ?? ''));
            break;

        case 'turma_editada':
            $categoria = 'Turmas';
            $tom = 'info';
            $titulo = 'Editou turma';
            $ant = trim((string) ($detalhes['nome_anterior'] ?? ''));
            $novo = trim((string) ($detalhes['nome'] ?? ''));
            $descricao = ($ant !== '' && $novo !== '' && $ant !== $novo)
                ? sprintf('%s → %s', $ant, $novo)
                : $novo;
            break;

        case 'turma_excluida':
            $categoria = 'Turmas';
            $tom = 'erro';
            $titulo = 'Excluiu turma';
            $descricao = trim((string) ($detalhes['nome'] ?? ''));
            break;

        case 'pedido_apagado':
            $categoria = 'Pedidos';
            $tom = 'erro';
            $idPed = (int) ($detalhes['id_pedido'] ?? 0);
            $titulo = $idPed > 0 ? sprintf('Apagou pedido #%03d', $idPed) : 'Apagou pedido';
            $descricao = $nomeAlvo !== '' ? 'Solicitante: ' . $nomeAlvo : 'Registro removido permanentemente.';
            break;

        case 'componente_criado':
            $categoria = 'Catálogo';
            $tom = 'sucesso';
            $titulo = 'Cadastrou item no catálogo';
            $nomeComp = trim((string) ($detalhes['nome'] ?? ''));
            $qtd = isset($detalhes['qtd_disponivel']) ? (int) $detalhes['qtd_disponivel'] : null;
            $descricao = $nomeComp;
            if ($qtd !== null) {
                $descricao .= ($descricao !== '' ? ' · ' : '') . $qtd . ' em estoque';
            }
            break;

        case 'componente_editado':
            $categoria = 'Catálogo';
            $tom = 'info';
            $titulo = 'Editou item do catálogo';
            $descricao = trim((string) ($detalhes['nome'] ?? ''));
            break;

        case 'componente_consertado':
            $categoria = 'Catálogo';
            $tom = 'sucesso';
            $titulo = 'Registrou conserto no catálogo';
            $nomeComp = trim((string) ($detalhes['nome'] ?? ''));
            $descricao = $nomeComp !== '' ? $nomeComp . ' (1 unidade retornou para disponível)' : '1 unidade retornou para disponível.';
            break;

        case 'componente_excluido':
            $categoria = 'Catálogo';
            $tom = 'erro';
            $titulo = 'Excluiu item do catálogo';
            $descricao = trim((string) ($detalhes['nome'] ?? ''));
            break;

        case 'visualizacao_iniciada':
            $categoria = 'Sistema';
            $tom = 'neutro';
            $modo = (string) ($detalhes['modo'] ?? '');
            $titulo = 'Abriu modo de visualização';
            $descricao = $modo !== '' ? 'Visualizando como ' . auditoriaRotuloPerfil($modo) . '.' : '';
            break;

        case 'relatorio_marcado_como_visto':
            $categoria = 'Relatórios';
            $tom = 'sucesso';
            $idRel = (int) ($detalhes['id'] ?? 0);
            $titulo = 'Marcou relatório como visto';
            $descricao = $idRel > 0 ? 'Relatório #' . $idRel : '';
            break;

        case 'relatorio_arquivado':
            $categoria = 'Relatórios';
            $tom = 'alerta';
            $idRel = (int) ($detalhes['id'] ?? 0);
            $titulo = 'Arquivou relatório';
            $descricao = $idRel > 0 ? 'Relatório #' . $idRel : '';
            break;

        case 'relatorio_desarquivado':
            $categoria = 'Relatórios';
            $tom = 'info';
            $idRel = (int) ($detalhes['id'] ?? 0);
            $titulo = 'Desarquivou relatório';
            $descricao = $idRel > 0 ? 'Relatório #' . $idRel : '';
            break;

        case 'relatorio_exportado':
            $categoria = 'Relatórios';
            $tom = 'info';
            $idRel = (int) ($detalhes['id'] ?? 0);
            $fmt = strtoupper(trim((string) ($detalhes['formato'] ?? '')));
            $titulo = 'Exportou relatório';
            $partes = [];
            if ($idRel > 0) {
                $partes[] = 'Relatório #' . $idRel;
            }
            if ($fmt !== '') {
                $partes[] = 'Formato ' . $fmt;
            }
            $descricao = implode(' · ', $partes);
            break;

        case 'relatorio_consultado':
            $categoria = 'Relatórios';
            $tom = 'info';
            $idRel = (int) ($detalhes['id'] ?? 0);
            $titulo = 'Visualizou relatório';
            $descricao = $idRel > 0 ? 'Abriu o relatório #' . $idRel : 'Abriu um relatório.';
            break;

        case 'relatorio_listado':
            $categoria = 'Relatórios';
            $tom = 'neutro';
            $lista = auditoriaRotuloListaRelatorio((string) ($detalhes['lista'] ?? ''));
            $tipo = auditoriaRotuloTipoRelatorio((string) ($detalhes['tipo'] ?? ''));
            $titulo = 'Consultou lista de relatórios';
            $descricao = 'Aba: ' . $lista . ($tipo !== '' ? ' · Tipo: ' . $tipo : '');
            break;

        case 'relatorio_gerado':
            $categoria = 'Relatórios';
            $tom = 'sucesso';
            $idRel = (int) ($detalhes['id'] ?? 0);
            $tipo = auditoriaRotuloTipoRelatorio((string) ($detalhes['tipo'] ?? ''));
            $titulo = 'Gerou relatório';
            $descricao = trim(($idRel > 0 ? 'Relatório #' . $idRel : '') . ($tipo !== '' ? ' (' . $tipo . ')' : ''));
            break;

        case 'perfil_atualizado':
            $categoria = 'Conta';
            $tom = 'info';
            $titulo = 'Atualizou dados do próprio perfil';
            $campos = is_array($detalhes['campos'] ?? null) ? array_filter($detalhes['campos'], 'is_string') : [];
            $descricao = !empty($campos) ? 'Campos: ' . implode(', ', $campos) : 'Informações pessoais salvas.';
            break;

        case 'perfil_foto_atualizada':
            $categoria = 'Conta';
            $tom = 'info';
            $titulo = 'Alterou foto de perfil';
            $descricao = 'Nova imagem aplicada à conta.';
            break;

        case 'email_confirmado':
            $categoria = 'Conta';
            $tom = 'sucesso';
            $titulo = 'Confirmou e-mail da conta';
            $descricao = 'Endereço de e-mail validado.';
            break;

        default:
            $titulo = ucfirst(str_replace('_', ' ', $acao !== '' ? $acao : 'Ação registrada'));
            $tabela = trim((string) ($row['tabela_afetada'] ?? ''));
            if ($tabela !== '') {
                $descricao = 'Registro em ' . $tabela;
            }
            break;
    }

    return [
        'id_log' => (int) ($row['id_log'] ?? 0),
        'acao' => $acao,
        'titulo' => $titulo,
        'descricao' => $descricao,
        'categoria' => $categoria,
        'tom' => $tom,
        'data_hora' => (string) ($row['data_hora'] ?? ''),
        'data_hora_fmt' => auditoriaFormatarDataHora($row['data_hora'] ?? null),
    ];
}

function listarHistoricoAdmin(
    PDO $pdo,
    int $adminId,
    string $filtro = 'todos',
    int $pagina = 1,
    int $porPagina = AUDITORIA_ADMIN_POR_PAGINA
): array {
    if (!isset(AUDITORIA_ADMIN_FILTROS[$filtro])) {
        $filtro = 'todos';
    }
    if ($filtro === 'navegador') {
        return [
            'itens' => [],
            'total' => 0,
            'pagina' => 1,
            'tem_mais' => false,
            'filtro' => 'navegador',
        ];
    }
    $pagina = max(1, $pagina);
    $porPagina = max(1, min(100, $porPagina));
    $offset = ($pagina - 1) * $porPagina;
    $limite = $porPagina + 1;

    $where = ['id_user = ?', 'data_hora >= ' . HISTORICO_CORTE_SQL];
    $params = [$adminId];

    if ($filtro === 'alteracoes') {
        $placeholders = implode(',', array_fill(0, count(AUDITORIA_ADMIN_CONSULTAS), '?'));
        $where[] = "acao NOT IN ($placeholders)";
        $params = array_merge($params, AUDITORIA_ADMIN_CONSULTAS);
    } elseif (isset(AUDITORIA_ADMIN_GRUPOS[$filtro])) {
        $acoes = AUDITORIA_ADMIN_GRUPOS[$filtro];
        $placeholders = implode(',', array_fill(0, count($acoes), '?'));
        $where[] = "acao IN ($placeholders)";
        $params = array_merge($params, $acoes);
    } else {
        $placeholders = implode(',', array_fill(0, count(AUDITORIA_ADMIN_OCULTOS_BD), '?'));
        $where[] = "acao NOT IN ($placeholders)";
        $params = array_merge($params, AUDITORIA_ADMIN_OCULTOS_BD);
    }

    $whereSql = implode(' AND ', $where);

    $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM Log_Auditoria WHERE {$whereSql}");
    $stmtTotal->execute($params);
    $total = (int) $stmtTotal->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT id_log, acao, tabela_afetada, detalhes_json, data_hora
         FROM Log_Auditoria
         WHERE {$whereSql}
         ORDER BY data_hora DESC, id_log DESC
         LIMIT {$limite} OFFSET {$offset}"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $temMais = count($rows) > $porPagina;
    if ($temMais) {
        $rows = array_slice($rows, 0, $porPagina);
    }

    $idsResolver = [];
    foreach ($rows as $row) {
        if (empty($row['detalhes_json']) || !is_string($row['detalhes_json'])) {
            continue;
        }
        $dec = json_decode($row['detalhes_json'], true);
        if (!is_array($dec)) {
            continue;
        }
        $idAlvo = isset($dec['id_usuario']) ? (int) $dec['id_usuario'] : 0;
        $nomeAlvo = trim((string) ($dec['nome_usuario'] ?? ''));
        if ($idAlvo > 0 && $nomeAlvo === '') {
            $idsResolver[$idAlvo] = $idAlvo;
        }
    }

    $mapaUsuarios = [];
    if (!empty($idsResolver)) {
        $idsLista = array_values($idsResolver);
        $ph = implode(',', array_fill(0, count($idsLista), '?'));
        $stmtUsers = $pdo->prepare("SELECT id_user, nome FROM Usuario WHERE id_user IN ($ph)");
        $stmtUsers->execute($idsLista);
        foreach ($stmtUsers->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $mapaUsuarios[(int) $u['id_user']] = (string) $u['nome'];
        }
    }

    $itens = [];
    foreach ($rows as $row) {
        $itens[] = formatarEventoAuditoriaAdmin($row, $mapaUsuarios);
    }

    return [
        'itens' => $itens,
        'total' => $total,
        'pagina' => $pagina,
        'tem_mais' => $temMais,
        'filtro' => $filtro,
    ];
}
