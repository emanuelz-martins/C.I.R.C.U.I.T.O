<?php
declare(strict_types=1);

const RELATORIO_TIPOS = [
    'estoque' => 'Relatório de estoque',
    'emprestimos' => 'Relatório de empréstimos',
    'gerencial' => 'Relatório gerencial',
];

const RELATORIO_STATUS_PEDIDO = [
    'pendente' => 'Pendente',
    'aprovado' => 'Aprovado',
    'em-separacao' => 'Em separação',
    'pronto-para-retirada' => 'Pronto para retirada',
    'em-andamento' => 'Em andamento',
    'em-atraso' => 'Em atraso',
    'renovacao-solicitada' => 'Renovação solicitada',
    'em-atendimento-lab' => 'Em atendimento',
    'finalizado' => 'Finalizado',
    'devolvido' => 'Devolvido',
    'negado' => 'Negado',
    'cancelado' => 'Cancelado',
];

const RELATORIO_STATUS_ESTOQUE = [
    'disponivel' => 'Disponível',
    'indisponivel' => 'Indisponível',
    'manutencao' => 'Em manutenção',
];
const RELATORIO_STATUS_COMPONENTE_SQL = "CASE
    WHEN c.status_atual IN ('manutencao', 'em-manutencao', 'em_manutencao', 'em manutenção') THEN 'manutencao'
    WHEN c.status_atual = 'disponivel' AND c.qtd_disponivel > GREATEST(COALESCE(c.nivel_minimo, 0), 0) THEN 'disponivel'
    WHEN COALESCE(c.qtd_manutencao, 0) > 0 THEN 'manutencao'
    ELSE 'indisponivel' END";

const RELATORIO_ESTADOS_DEVOLUCAO = [
    'ok' => 'Sem problemas',
    'sem-problemas' => 'Sem problemas',
    'manutencao' => 'Em manutenção',
    'parcial-manutencao' => 'Parcial · Em manutenção',
    'danificado' => 'Danificado (indisponível)',
    'indisponivel' => 'Danificado (indisponível)',
    'parcial-danificado' => 'Parcial · Danificado',
];

const RELATORIO_TIPOS_MOVIMENTACAO = [
    'devolucao' => 'Devolução sem problemas',
    'manutencao' => 'Enviado para manutenção',
    'conserto' => 'Consertado (retornou ao estoque)',
    'baixa_dano' => 'Baixa por dano / indisponível',
    'indisponivel' => 'Marcado como indisponível',
    'recuperacao' => 'Recuperado para disponível',
    'ajuste_entrada' => 'Entrada manual no estoque',
    'ajuste_saida' => 'Saída manual do estoque',
];

const RELATORIO_DISPONIBILIDADE = ['com-saldo' => 'Com unidades disponíveis', 'sem-saldo' => 'Sem unidades disponíveis'];
const RELATORIO_AGRUPAMENTOS = ['mes' => 'Mês', 'categoria' => 'Categoria', 'usuario' => 'Estudante'];
const RELATORIO_CAMPUS = 'Laboratório de Hardware · IFFar Frederico Westphalen';

function relatorioAgora(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
}

function relatorioData(?string $valor, bool $comHora = false): string
{
    if (!$valor || str_starts_with($valor, '0000-00-00')) {
        return '—';
    }
    $data = new DateTimeImmutable($valor);
    return $data->format($comHora && strlen($valor) > 10 ? 'd/m/Y H:i' : 'd/m/Y');
}

function relatorioRotulo(string $valor): string
{
    return mb_convert_case(str_replace(['-', '_'], ' ', $valor), MB_CASE_TITLE, 'UTF-8');
}

function relatorioOpcoes(PDO $pdo, string $tipo): array
{
    return [
        'categoria' => $pdo->query('SELECT id_cat, nome FROM Categoria ORDER BY nome, id_cat')->fetchAll(PDO::FETCH_KEY_PAIR),
        'item' => $tipo === 'emprestimos'
            ? $pdo->query('SELECT id_comp, nome FROM Componente ORDER BY nome, id_comp')->fetchAll(PDO::FETCH_KEY_PAIR) : [],
        'usuario' => $tipo !== 'estoque' ? $pdo->query(
            "SELECT u.id_user, u.nome FROM Usuario u
             WHERE u.tipo_perfil = 'estudante' OR EXISTS (SELECT 1 FROM Pedido p WHERE p.id_user = u.id_user)
             ORDER BY u.nome, u.id_user"
        )->fetchAll(PDO::FETCH_KEY_PAIR) : [],
    ];
}

function relatorioFiltros(string $tipo, array $entrada, array $opcoes, DateTimeImmutable $agora): array
{
    $filtros = [];
    $rotulos = [];
    $listas = ['categoria' => 'Categoria'] + match ($tipo) {
        'emprestimos' => ['usuario' => 'Estudante', 'item' => 'Item'],
        'gerencial' => ['usuario' => 'Estudante'],
        default => [],
    };
    foreach ($listas as $campo => $titulo) {
        $valor = $entrada[$campo] ?? '';
        if ($valor === '') {
            continue;
        }
        $id = filter_var($valor, FILTER_VALIDATE_INT);
        if ($id === false || !isset($opcoes[$campo][$id])) {
            throw new DomainException('Revise os filtros selecionados.');
        }
        $filtros[$campo] = $id;
        $rotulos[$titulo] = $opcoes[$campo][$id];
    }

    if ($tipo !== 'gerencial') {
        $lista = $tipo === 'estoque' ? RELATORIO_STATUS_ESTOQUE : RELATORIO_STATUS_PEDIDO;
        $status = $entrada['status'] ?? '';
        if ($status !== '') {
            if (!is_string($status) || !isset($lista[$status])) {
                throw new DomainException('Selecione um status da lista.');
            }
            $filtros['status'] = $status;
            $rotulos['Status'] = $lista[$status];
        }
    }

    if ($tipo === 'estoque') {
        $disponibilidade = $entrada['disponibilidade'] ?? '';
        if ($disponibilidade !== '') {
            if (!is_string($disponibilidade) || !isset(RELATORIO_DISPONIBILIDADE[$disponibilidade])) {
                throw new DomainException('Selecione uma disponibilidade da lista.');
            }
            $filtros['disponibilidade'] = $disponibilidade;
            $rotulos['Disponibilidade'] = RELATORIO_DISPONIBILIDADE[$disponibilidade];
        }
        return [$filtros, $rotulos];
    }
    if ($tipo === 'emprestimos' && ($entrada['status_item'] ?? '') !== '') {
        $statusItem = $entrada['status_item'];
        if (!is_string($statusItem) || !isset(RELATORIO_STATUS_ESTOQUE[$statusItem])) {
            throw new DomainException('Selecione um status de componente da lista.');
        }
        $filtros['status_item'] = $statusItem;
        $rotulos['Status atual do componente'] = RELATORIO_STATUS_ESTOQUE[$statusItem];
    }

    $periodo = $entrada['periodo'] ?? '';
    if (in_array($periodo, ['7', '30'], true)) {
        $entrada['de'] = $agora->modify('-' . ((int) $periodo - 1) . ' days')->format('Y-m-d');
        $entrada['ate'] = $agora->format('Y-m-d');
    } elseif ($periodo !== '') {
        throw new DomainException('Selecione um período da lista.');
    }
    foreach (['de' => 'De', 'ate' => 'Até'] as $campo => $rotulo) {
        $valor = $entrada[$campo] ?? '';
        if ($valor === '') {
            continue;
        }
        $data = is_string($valor) && preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $valor)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $valor) : false;
        if (!$data || $data->format('Y-m-d') !== $valor) {
            throw new DomainException('Informe datas válidas para o período.');
        }
        $filtros[$campo] = $valor;
        $rotulos[$rotulo] = relatorioData($valor);
    }
    if (isset($filtros['de'], $filtros['ate']) && $filtros['de'] > $filtros['ate']) {
        throw new DomainException('A data inicial deve ser anterior ou igual à data final.');
    }

    if ($tipo === 'gerencial') {
        $agrupar = $entrada['agrupar'] ?? 'mes';
        $anonimo = ($entrada['anonimo'] ?? '') === '1';
        if (!is_string($agrupar) || !isset(RELATORIO_AGRUPAMENTOS[$agrupar])) {
            throw new DomainException('Selecione um agrupamento da lista.');
        }
        if ($anonimo && ($agrupar === 'usuario' || isset($filtros['usuario']))) {
            throw new DomainException('Para anonimizar, agrupe por mês ou categoria e use todos os estudantes.');
        }
        $filtros['agrupar'] = $agrupar;
        $filtros['anonimo'] = $anonimo;
        $rotulos['Agrupamento'] = RELATORIO_AGRUPAMENTOS[$agrupar];
    }
    return [$filtros, $rotulos];
}

function relatorioLinhasEstoque(PDO $pdo, array $filtros): array
{
    $where = [];
    $params = [];
    if (isset($filtros['categoria'])) {
        $where[] = 'c.id_cat = ?';
        $params[] = $filtros['categoria'];
    }
    if (isset($filtros['status'])) {
        $statusFiltro = $filtros['status'];
        if ($statusFiltro === 'manutencao') {
            $where[] = "(c.situacao = 'manutencao' OR c.saldo_manut > 0)";
        } elseif ($statusFiltro === 'indisponivel') {
            $where[] = "(c.situacao = 'indisponivel' OR c.saldo_indisp > 0)";
        } else {
            $where[] = 'c.situacao = ?';
            $params[] = $statusFiltro;
        }
    }
    if (isset($filtros['disponibilidade'])) {
        $where[] = $filtros['disponibilidade'] === 'com-saldo' ? "c.situacao = 'disponivel'" : "c.situacao <> 'disponivel'";
    }
    $condicao = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $situacao = RELATORIO_STATUS_COMPONENTE_SQL;
    // O saldo disponível já é abatido na aprovação; somamos reservas, empréstimos, manutenção e indisponíveis ao total.
    $stmt = $pdo->prepare("
        SELECT c.id_comp, c.nome, cat.nome AS categoria, c.situacao,
               CASE WHEN c.status_atual = 'disponivel' OR (c.status_atual = 'indisponivel' AND c.saldo_disp <= c.nivel_minimo)
                    THEN c.saldo_disp ELSE 0 END AS disponiveis,
               c.saldo_manut + CASE
                   WHEN c.status_atual IN ('manutencao', 'em-manutencao', 'em_manutencao', 'em manutenção')
                   THEN c.saldo_disp ELSE 0 END AS manutencao,
               c.saldo_indisp + CASE
                   WHEN c.status_atual NOT IN ('disponivel', 'manutencao', 'em-manutencao', 'em_manutencao', 'em manutenção')
                    AND NOT (c.status_atual = 'indisponivel' AND c.saldo_disp <= c.nivel_minimo)
                   THEN c.saldo_disp ELSE 0 END AS indisponiveis,
               COALESCE(uso.reservados, 0) AS reservados, COALESCE(uso.emprestados, 0) AS emprestados,
               c.saldo_disp + c.saldo_manut + c.saldo_indisp + COALESCE(uso.reservados, 0) + COALESCE(uso.emprestados, 0) AS total
        FROM (
            SELECT c.id_comp, c.id_cat, c.nome, c.status_atual,
                   c.qtd_disponivel AS saldo_disp, GREATEST(COALESCE(c.nivel_minimo, 0), 0) AS nivel_minimo,
                   COALESCE(c.qtd_manutencao, 0) AS saldo_manut,
                   COALESCE(c.qtd_indisponivel, 0) AS saldo_indisp,
                   {$situacao} AS situacao
            FROM Componente c
        ) c
        JOIN Categoria cat ON cat.id_cat = c.id_cat
        LEFT JOIN (
            SELECT ip.id_comp,
                   SUM(CASE WHEN p.status IN ('aprovado', 'em-separacao', 'pronto-para-retirada')
                            THEN COALESCE(ip.qtd_aprovada, ip.qtd_solicitada) ELSE 0 END) AS reservados,
                   SUM(CASE WHEN p.status IN ('em-andamento', 'em-atraso', 'renovacao-solicitada', 'em-atendimento-lab')
                                 AND p.data_devolucao_real IS NULL
                            THEN COALESCE(ip.qtd_aprovada, ip.qtd_solicitada) ELSE 0 END) AS emprestados
            FROM Item_Pedido ip JOIN Pedido p ON p.id_pedido = ip.id_pedido
            WHERE p.status IN ('aprovado', 'em-separacao', 'pronto-para-retirada', 'em-andamento',
                               'em-atraso', 'renovacao-solicitada', 'em-atendimento-lab')
            GROUP BY ip.id_comp
        ) uso ON uso.id_comp = c.id_comp
        {$condicao}
        ORDER BY c.nome, c.id_comp
    ");
    $stmt->execute($params);
    return array_map(static function (array $linha): array {
        $linha['situacao'] = RELATORIO_STATUS_ESTOQUE[$linha['situacao']];
        foreach (['id_comp', 'total', 'disponiveis', 'reservados', 'emprestados', 'manutencao', 'indisponiveis'] as $campo) {
            $linha[$campo] = (int) $linha[$campo];
        }
        return $linha;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function relatorioBuscarPedidos(PDO $pdo, array $filtros, DateTimeImmutable $agora): array
{
    $where = [];
    $params = [$agora->format('Y-m-d')];
    $comparacoes = [
        'categoria' => 'c.id_cat = ?', 'item' => 'ip.id_comp = ?', 'usuario' => 'p.id_user = ?',
        'status' => 'p.situacao = ?', 'de' => 'DATE(p.atualizacao) >= ?', 'ate' => 'DATE(p.atualizacao) <= ?',
        'status_item' => 'c.id_comp IS NOT NULL AND (' . RELATORIO_STATUS_COMPONENTE_SQL . ') = ?',
    ];
    foreach ($comparacoes as $chave => $condicao) {
        if (isset($filtros[$chave])) {
            $where[] = $condicao;
            $params[] = $filtros[$chave];
        }
    }
    $condicao = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $stmt = $pdo->prepare("
        SELECT p.id_pedido, u.id_user, u.nome AS usuario, u.bloqueado, p.situacao, p.atualizacao,
               p.data_retirada_real, p.data_devolucao_real, p.data_devolucao_prevista,
               p.retirada_registrada_em, p.devolucao_registrada_em,
               c.nome AS componente, c.id_cat, cat.nome AS categoria,
               COALESCE(ip.qtd_aprovada, ip.qtd_solicitada, 0) AS quantidade, ip.estado_devolucao
        FROM (
            SELECT p.*,
                   COALESCE(p.data_atualizacao, GREATEST(p.data_criacao,
                            COALESCE(p.data_retirada_real, p.data_criacao),
                            COALESCE(p.data_devolucao_real, p.data_criacao))) AS atualizacao,
                   CASE WHEN p.status = 'enviado' THEN 'pendente'
                        WHEN p.status = 'em-andamento' AND p.data_devolucao_real IS NULL AND p.data_devolucao_prevista < ?
                        THEN 'em-atraso' ELSE p.status END AS situacao
            FROM Pedido p
        ) p
        JOIN Usuario u ON u.id_user = p.id_user
        LEFT JOIN Item_Pedido ip ON ip.id_pedido = p.id_pedido
        LEFT JOIN Componente c ON c.id_comp = ip.id_comp
        LEFT JOIN Categoria cat ON cat.id_cat = c.id_cat
        {$condicao}
        ORDER BY p.atualizacao DESC, p.id_pedido DESC, ip.id_item
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function relatorioLinhasEmprestimos(array $pedidos): array
{
    return array_map(static function (array $linha): array {
        $retirada = $linha['retirada_registrada_em'] ?? $linha['data_retirada_real'];
        $devolucao = $linha['devolucao_registrada_em'] ?? $linha['data_devolucao_real'];
        $status = $linha['situacao'];
        return [
            'pedido' => '#' . $linha['id_pedido'],
            'usuario' => $linha['usuario'],
            'componente' => $linha['componente'] ?? '—',
            'categoria' => $linha['categoria'] ?? '—',
            'quantidade' => $linha['componente'] === null ? '—' : (int) $linha['quantidade'],
            'retirada' => relatorioData($retirada, true),
            'prevista' => relatorioData($linha['data_devolucao_prevista']),
            'devolucao' => relatorioData($devolucao, true),
            'estado' => $linha['estado_devolucao']
                ? (RELATORIO_ESTADOS_DEVOLUCAO[$linha['estado_devolucao']] ?? relatorioRotulo($linha['estado_devolucao']))
                : ($devolucao ? 'Registrada' : ($retirada ? 'A devolver' : '—')),
            'atualizacao' => relatorioData($linha['atualizacao']),
            'situacao' => RELATORIO_STATUS_PEDIDO[$status] ?? relatorioRotulo($status),
            'status' => $status,
        ];
    }, $pedidos);
}

function relatorioAtualizarGrupo(array &$grupo, array $linha): void
{
    $pedido = (int) $linha['id_pedido'];
    $status = $linha['situacao'];
    $grupo['reservas'][$pedido] = true;
    if (!(int) $linha['bloqueado']) {
        $grupo['ativos'][(int) $linha['id_user']] = true;
    }
    $devolvido = !empty($linha['data_devolucao_real']) || in_array($status, ['finalizado', 'devolvido'], true);
    if ($devolvido) {
        $grupo['devolucoes'][$pedido] = true;
        $grupo['unidades_devolvidas'] += (int) $linha['quantidade'];
    } elseif (!in_array($status, ['negado', 'cancelado'], true)) {
        $grupo['pendencias'][$pedido] = true;
    }
    if ($devolvido || !empty($linha['data_retirada_real'])
        || in_array($status, ['em-andamento', 'em-atraso', 'renovacao-solicitada'], true)) {
        $grupo['unidades_retiradas'] += (int) $linha['quantidade'];
    }
}

function relatorioGerencial(PDO $pdo, array $pedidos, array $filtros): array
{
    $colunas = [
        'reservas' => 'Reservas solicitadas', 'devolucoes' => 'Devoluções', 'pendencias' => 'Pendências',
        'ativos' => 'Usuários ativos no recorte', 'unidades_retiradas' => 'Unidades retiradas',
        'unidades_devolvidas' => 'Unidades devolvidas',
    ];
    $vazio = ['reservas' => [], 'devolucoes' => [], 'pendencias' => [], 'ativos' => [], 'unidades_retiradas' => 0, 'unidades_devolvidas' => 0];
    $totais = $vazio;
    $grupos = [];
    $agrupar = $filtros['agrupar'];
    foreach ($pedidos as $linha) {
        [$chave, $nome] = match ($agrupar) {
            'categoria' => [(string) $linha['id_cat'], $linha['categoria'] ?? 'Sem categoria'],
            'usuario' => [(int) $linha['id_user'], $linha['usuario']],
            default => [substr($linha['atualizacao'], 0, 7), substr($linha['atualizacao'], 5, 2) . '/' . substr($linha['atualizacao'], 0, 4)],
        };
        $grupos[$chave] ??= ['grupo' => $nome] + $vazio;
        relatorioAtualizarGrupo($grupos[$chave], $linha);
        relatorioAtualizarGrupo($totais, $linha);
    }
    $resumir = static function (array $grupo): array {
        foreach (['reservas', 'devolucoes', 'pendencias', 'ativos'] as $campo) {
            $grupo[$campo] = count($grupo[$campo]);
        }
        return $grupo;
    };
    $secoes = [
        ['titulo' => 'Resumo do período', 'colunas' => $colunas, 'linhas' => [$resumir($totais)]],
        ['titulo' => 'Por ' . mb_strtolower(RELATORIO_AGRUPAMENTOS[$agrupar]), 'colunas' => ['grupo' => RELATORIO_AGRUPAMENTOS[$agrupar]] + $colunas,
            'linhas' => array_values(array_map($resumir, $grupos))],
    ];
    if (!isset($filtros['usuario'])) {
        $where = [];
        $params = [];
        foreach (['categoria' => 'c.id_cat = ?', 'de' => 'm.data >= ?', 'ate' => 'm.data <= ?'] as $campo => $condicao) {
            if (isset($filtros[$campo])) {
                $where[] = $condicao;
                $params[] = $filtros[$campo];
            }
        }
        $condicao = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $stmt = $pdo->prepare("SELECT cat.nome AS categoria, m.tipo, COUNT(*) AS movimentos, SUM(m.quantidade) AS quantidade
            FROM Movimentacao_Estoque m JOIN Componente c ON c.id_comp = m.id_comp
            JOIN Categoria cat ON cat.id_cat = c.id_cat {$condicao}
            GROUP BY cat.id_cat, cat.nome, m.tipo ORDER BY cat.nome, m.tipo");
        $stmt->execute($params);
        $movimentos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($movimentos as &$movimento) {
            $tipoMov = (string) ($movimento['tipo'] ?? '');
            $movimento['tipo'] = RELATORIO_TIPOS_MOVIMENTACAO[$tipoMov] ?? relatorioRotulo($tipoMov);
            $movimento['movimentos'] = (int) $movimento['movimentos'];
            $movimento['quantidade'] = (int) $movimento['quantidade'];
        }
        unset($movimento);
        $secoes[] = ['titulo' => 'Movimentações registradas no estoque',
            'colunas' => ['categoria' => 'Categoria', 'tipo' => 'Tipo', 'movimentos' => 'Registros', 'quantidade' => 'Unidades'],
            'linhas' => $movimentos];
    }
    return $secoes;
}

function relatorioPreparar(PDO $pdo, string $tipo, array $filtros, array $rotulos, DateTimeImmutable $agora): array
{
    $ids = [];
    if ($tipo === 'estoque') {
        $linhas = relatorioLinhasEstoque($pdo, $filtros);
        $secoes = [['titulo' => 'Itens do estoque', 'linhas' => $linhas, 'colunas' => [
            'id_comp' => 'Código', 'nome' => 'Componente', 'categoria' => 'Categoria', 'situacao' => 'Status',
            'total' => 'Total no inventário', 'disponiveis' => 'Aptas', 'reservados' => 'Reservados', 'emprestados' => 'Emprestados',
            'manutencao' => 'Em manutenção', 'indisponiveis' => 'Indisponíveis',
        ]]];
        $total = count($linhas);
    } else {
        $pedidos = relatorioBuscarPedidos($pdo, $filtros, $agora);
        $ids = array_values(array_unique(array_map('intval', array_column($pedidos, 'id_pedido'))));
        $total = count($ids);
        $secoes = $tipo === 'gerencial' ? relatorioGerencial($pdo, $pedidos, $filtros)
            : [['titulo' => 'Histórico de pedidos', 'linhas' => relatorioLinhasEmprestimos($pedidos), 'colunas' => [
                'pedido' => 'Pedido', 'usuario' => 'Estudante', 'componente' => 'Componente', 'categoria' => 'Categoria',
                'quantidade' => 'Qtd.', 'situacao' => 'Status', 'atualizacao' => 'Atualização', 'retirada' => 'Retirada',
                'prevista' => 'Prazo', 'devolucao' => 'Devolução', 'estado' => 'Estado da devolução',
            ]]];
    }
    return [
        ['filtros' => $rotulos, 'secoes' => $secoes, 'anonimo' => $filtros['anonimo'] ?? false],
        $tipo === 'emprestimos' ? $ids : [],
        $total,
    ];
}
