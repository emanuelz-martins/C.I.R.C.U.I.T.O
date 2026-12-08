<?php
require_once __DIR__ . '/includes/auth_check.php';
checkAccess(['estudante', 'laboratorista', 'admin']);

$user_perfil = (string) ($_SESSION['auth_user']['perfil'] ?? 'desconhecido');
if ($user_perfil === 'laboratorista') {
    header('Location: pages_laboratorista/index.php');
    exit;
}
if ($user_perfil === 'admin' && ($_SESSION['admin_visualizacao'] ?? '') !== 'estudante') {
    header('Location: pages_admin/index.php');
    exit;
}

require_once '../src/config/database.php';
require_once 'includes/pre_bloqueio_aluno.php';
require_once __DIR__ . '/../src/services/estoque.php';

/* ── Dados do usuário autenticado (via sessão) ── */
$authUser = $_SESSION['auth_user'] ?? [];
$usuario_nome = is_array($authUser) ? (string) ($authUser['nome'] ?? '') : '';
$usuario_tipo_conta = is_array($authUser) ? (string) ($authUser['perfil'] ?? '') : '';
$alunoPreBloqueado = false;

/* ── Categorias e componentes: serão carregados do BD ── */
$busca = trim((string) ($_GET['q'] ?? ''));
$categorias = [];
$total_itens = 0;
$db_ok = false;

try {
    $pdo = db();
    $idUsuario = (int) ($authUser['id'] ?? $authUser['id_user'] ?? 0);
    $statusPreBloqueio = aluno_pre_bloqueio_status($pdo, $idUsuario);
    $alunoPreBloqueado = ($statusPreBloqueio['pre_bloqueado'] ?? false) === true;

    /* Busca categorias e componentes (quando há termo, filtra apenas por nome do componente ou da categoria) */
    if ($busca !== '') {
        $termoLike = '%' . strtr($busca, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $stmt = $pdo->prepare("
            SELECT
                cat.id_cat,
                cat.nome,
                c.id_comp,
                c.nome AS comp_nome,
                c.descricao,
                c.qtd_disponivel,
                c.qtd_max_user,
                c.nivel_minimo,
                c.imagem_url,
                c.status_atual
            FROM Categoria cat
            INNER JOIN Componente c ON c.id_cat = cat.id_cat
            WHERE c.nome LIKE :q_comp ESCAPE '\\\\'
               OR cat.nome LIKE :q_cat ESCAPE '\\\\'
            ORDER BY cat.nome, c.nome
        ");
        $stmt->execute([
            'q_comp' => $termoLike,
            'q_cat'  => $termoLike,
        ]);
    } else {
        $stmt = $pdo->prepare('
            SELECT
                cat.id_cat,
                cat.nome,
                c.id_comp,
                c.nome AS comp_nome,
                c.descricao,
                c.qtd_disponivel,
                c.qtd_max_user,
                c.nivel_minimo,
                c.imagem_url,
                c.status_atual
            FROM Categoria cat
            LEFT JOIN Componente c ON c.id_cat = cat.id_cat
            ORDER BY cat.nome, c.nome
        ');
        $stmt->execute();
    }
    $resultados = $stmt->fetchAll();
    $db_ok = true;

    /* Agrupa componentes por categoria */
    foreach ($resultados as $row) {
        $cat_id = $row['id_cat'];
        if (!isset($categorias[$cat_id])) {
            $categorias[$cat_id] = [
                'id' => $cat_id,
                'nome' => $row['nome'],
                'itens' => [],
            ];
        }
        if (!empty($row['id_comp'])) {
            $estoqueEmprestavel = estoqueEmprestavel($row);
            $categorias[$cat_id]['itens'][] = [
                'id'           => $row['id_comp'],
                'nome'         => $row['comp_nome'],
                'descricao'    => $row['descricao'],
                'estoque'      => $estoqueEmprestavel,
                'qtd_max_user' => $row['qtd_max_user'],
                'img'          => resolverUrlImagem($row['imagem_url'] ?? ''),
                'disponivel'   => $estoqueEmprestavel > 0,
            ];
            $total_itens++;
        }
    }
    $categorias = array_values(array_filter(
        $categorias,
        static fn (array $cat): bool => !empty($cat['itens'])
    ));
} catch (Throwable) {
    /* BD indisponível – será exibido aviso na página */
}

$page_title = 'C.I.R.C.U.I.T.O.';
require_once 'includes/header.php';
?>

<style>
    /* ══════════════════════════════════════════
       CONTEÚDO PRINCIPAL
    ══════════════════════════════════════════ */
        .main {
            padding: 32px 40px 60px;
        }

        /* ── Card "Como usar a plataforma?" ──────── */
        .how-to-card {
            background-color: var(--bg-superficie);
            border: 1px solid var(--borda-padrao);
            border-radius: 20px;
            padding: 48px 56px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 48px;
            margin-bottom: 48px;
            align-items: start;
        }

        .how-to-title {
            font-size: 2.6rem;
            font-weight: 800;
            line-height: 1.15;
            color: var(--texto-principal);
            align-self: center;
        }

        .how-to-steps {
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .step h4 {
            font-size: 0.9rem;
            font-weight: 700;
            color: var(--texto-principal);
            margin-bottom: 3px;
        }

        .step p {
            font-size: 0.85rem;
            color: var(--texto-suave);
            line-height: 1.55;
        }

        .step p em {
            color: var(--texto-medio);
            font-style: italic;
        }

        /* ── Seções de categorias ─────────────────── */
        .category-section {
            margin-bottom: 48px;
        }

        .category-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--texto-principal);
            margin-bottom: 20px;
        }

        /* Carrossel */
        .carousel-wrapper {
            position: relative;
        }

        .carousel-track {
            display: flex;
            gap: 16px;
            overflow-x: auto;
            scroll-behavior: smooth;
            scrollbar-width: none;
            padding-bottom: 4px;
        }

        .carousel-track::-webkit-scrollbar { display: none; }

        .carousel-btn {
            position: absolute;
            top: 40%;
            transform: translateY(-50%);
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background-color: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            color: var(--texto-principal);
            font-size: 1.2rem;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 2;
            transition: background-color 0.15s;
        }

        .carousel-btn[hidden] { display: none; }

        .carousel-btn:hover { background-color: var(--bg-controle-ativo); }
        .carousel-btn.prev { left: -20px; }
        .carousel-btn.next { right: -20px; }

        /* ── Cards de componentes ─────────────────── */
        .component-card {
            flex: 0 0 240px;
            background-color: var(--bg-superficie-alt);
            border: 1px solid var(--borda-padrao);
            border-radius: 14px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: border-color 0.2s, transform 0.15s;
            cursor: pointer;
            text-decoration: none;
            color: inherit;
        }

        .component-card:hover {
            border-color: var(--borda-forte);
            transform: translateY(-2px);
        }

        .component-card.out-of-stock {
            opacity: 0.75;
            border-color: var(--borda-erro-sutil);
        }

        .component-card.out-of-stock:hover {
            transform: none;
            border-color: var(--borda-erro);
        }

        .card-img {
            width: 100%;
            aspect-ratio: 4/3;
            object-fit: contain;
            padding: 12px;
            background-color: var(--bg-midia);
            display: block;
        }

        .card-img-placeholder {
            width: 100%;
            aspect-ratio: 4/3;
            background-color: var(--bg-midia);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--icone-vazio);
        }

        .card-body {
            padding: 16px;
            flex: 1;
            display: flex;
            flex-direction: column;
        }

        .card-name {
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--texto-principal);
            margin-bottom: 6px;
        }

        .card-desc {
            font-size: 0.8rem;
            color: var(--texto-suave);
            line-height: 1.5;
            flex: 1;
            margin-bottom: 10px;
        }

        .card-stock {
            font-size: 0.78rem;
            color: var(--texto-auxiliar);
            margin-bottom: 14px;
        }

        .card-stock.out {
            color: var(--texto-erro);
            font-weight: 700;
        }

        .btn-add-cart {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            padding: 10px;
            background-color: var(--bg-controle);
            border: 1px solid var(--borda-controle);
            border-radius: 8px;
            color: var(--texto-principal);
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: background-color 0.15s;
        }

        .btn-add-cart:hover { background-color: var(--bg-controle-hover); }

        .btn-add-cart svg {
            width: 15px;
            height: 15px;
            flex-shrink: 0;
        }

        /* ══════════════════════════════════════════
           RESPONSIVO
        ══════════════════════════════════════════ */
        @media (max-width: 860px) {
            .main   { padding: 20px 16px 48px; }

            .how-to-card {
                grid-template-columns: 1fr;
                gap: 24px;
                padding: 24px 20px;
                margin-bottom: 32px;
            }

            .how-to-title { font-size: 1.75rem; }
            .category-title { font-size: 1.15rem; }
            .component-card { flex: 0 0 220px; }
        }

        @media (max-width: 480px) {
            .component-card { flex: 0 0 205px; }
            .card-img, .card-img-placeholder { height: 145px; }
            .how-to-card { padding: 20px 16px; border-radius: 16px; }
            .how-to-title { font-size: 1.55rem; }
        }

        .site-footer {
            border-top: 1px solid var(--borda-sutil);
            padding: 18px 40px 22px;
            color: var(--texto-auxiliar);
            font-size: 0.85rem;
            letter-spacing: 0.04em;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .site-footer .github-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--texto-auxiliar);
            transition: color 0.15s;
        }

        .site-footer .github-link:hover {
            color: var(--texto-principal);
        }

        .site-footer .github-link svg {
            width: 17px;
            height: 17px;
        }

        @media (max-width: 860px) {
            .site-footer { padding: 16px 20px 20px; }
        }
    </style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="index.php" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <form class="nav-search" action="index.php" method="GET">
        <input
            type="text"
            name="q"
            placeholder="Pesquise por categoria, nome do item, etc."
            value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
        >
        <button type="submit" aria-label="Buscar">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2.5"
                 stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
        </button>
    </form>

    <div class="nav-actions">

        <a href="pages_aluno/carrinho.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
            </svg>
            Carrinho
        </a>

        <a href="pages_aluno/verpedidos.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/>
                <line x1="3" y1="6" x2="21" y2="6"/>
                <path d="M16 10a4 4 0 0 1-8 0"/>
            </svg>
            Pedidos
        </a>

        <!-- Usuário + dropdown -->
        <div class="nav-user" id="navUser">
            <button class="nav-user-btn" onclick="toggleDropdown()" aria-haspopup="true">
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
                <?php require __DIR__ . '/includes/menu_perfil.php'; ?>
                <?php require __DIR__ . '/includes/menu_notificacoes.php'; ?>
                <a href="logout.php" role="menuitem">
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

<script>
    function toggleDropdown() {
        document.getElementById('navUser').classList.toggle('open');
    }
    document.addEventListener('click', function (e) {
        const navUser = document.getElementById('navUser');
        if (!navUser.contains(e.target)) navUser.classList.remove('open');
    });
</script>

<!-- ══════════════════ CONTEÚDO ══════════════════ -->
<main class="main">

    <?php if ($alunoPreBloqueado): ?>
    <div style="background-color:var(--bg-erro-card);border:1px solid var(--borda-erro);border-radius:14px;padding:14px 16px;color:var(--texto-erro);font-size:0.88rem;line-height:1.5;margin-bottom:18px;">
        <strong>Sua conta está bloqueada para novos pedidos.</strong>
        Resolva sua situação com um responsável ou <a href="pages_aluno/notificacoes.php" style="color:inherit;text-decoration:underline;font-weight:700;">abra suas notificações</a> para ver o motivo.
    </div>
    <?php endif; ?>

    <?php if ($busca === ''): ?>
    <!-- Card "Como usar a plataforma?" -->
    <section class="how-to-card">
        <h2 class="how-to-title">Como usar<br>a plataforma?</h2>

        <div class="how-to-steps">
            <div class="step">
                <h4>Explore o catálogo</h4>
                <p>Navegue pelos itens disponíveis e verifique suas especificações e quantidades em estoque.</p>
            </div>
            <div class="step">
                <h4>Adicione itens ao pedido</h4>
                <p>Escolha os itens que precisa e monte sua lista de empréstimo com as datas desejadas.</p>
            </div>
            <div class="step">
                <h4>Envie sua solicitação</h4>
                <p>Finalize o pedido e aguarde a análise do responsável pelo laboratório. Você será notificado quando for aprovado.</p>
            </div>
            <div class="step">
                <h4>Retire no laboratório</h4>
                <p>Vá até o Laboratório de Hardware para pegar seus componentes quando indicado <em>"Pronto para retirada"</em>.</p>
            </div>
            <div class="step">
                <h4>Acompanhe e devolva</h4>
                <p>Veja o status dos seus empréstimos, datas de devolução e pendências diretamente no painel.</p>
            </div>
        </div>
    </section>
    <?php else: ?>
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:28px;">
        <p style="color:var(--texto-secundario);font-size:0.95rem;">
            Resultados da busca por <strong style="color:var(--texto-principal);">"<?= htmlspecialchars($busca) ?>"</strong>
            (<?= $total_itens ?> <?= $total_itens === 1 ? 'item encontrado' : 'itens encontrados' ?>)
        </p>
        <a href="index.php" style="color:var(--texto-principal);font-size:0.88rem;font-weight:600;text-decoration:none;padding:8px 14px;border-radius:10px;background:var(--bg-controle);border:1px solid var(--borda-controle);">
            Limpar busca
        </a>
    </div>
    <?php endif; ?>

    <!-- Seções de categorias -->
    <?php if (!$db_ok): ?>
    <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-erro-sutil); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-secundario); margin-bottom: 40px;">
        <h2 style="color: var(--cor-erro); margin-bottom: 8px;">Banco de dados indisponível</h2>
        <p>Não foi possível carregar o catálogo. Verifique a conexão com o MySQL.</p>
    </div>
    <?php elseif (empty($categorias)): ?>
    <div style="background-color: var(--bg-superficie); border: 1px solid var(--borda-padrao); border-radius: 16px; padding: 40px; text-align: center; color: var(--texto-suave); margin-bottom: 40px;">
        <?php if ($busca !== ''): ?>
            <p style="margin-bottom:14px;">Nenhum componente ou categoria encontrado para <strong>"<?= htmlspecialchars($busca) ?>"</strong>.</p>
            <a href="index.php" style="display:inline-block;padding:10px 18px;border-radius:10px;background:var(--bg-controle);border:1px solid var(--borda-controle);color:var(--texto-principal);text-decoration:none;font-size:0.88rem;font-weight:600;">Ver catálogo completo</a>
        <?php else: ?>
            <p>Nenhuma categoria ou componente disponível no momento.</p>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <?php foreach ($categorias as $categoria): ?>
    <?php if (!empty($categoria['itens'])): ?>
    <section class="category-section">
        <h3 class="category-title"><?= htmlspecialchars($categoria['nome']) ?></h3>

        <div class="carousel-wrapper">
            <button type="button" class="carousel-btn prev" hidden
                    onclick="scrollCarousel('carousel-<?= $categoria['id'] ?>', -1)"
                    aria-label="Anterior">&#8249;</button>

            <div class="carousel-track" id="carousel-<?= $categoria['id'] ?>">
                <?php foreach ($categoria['itens'] as $item): ?>
                <a
                    class="component-card <?= !($item['disponivel'] ?? true) ? 'out-of-stock' : '' ?>"
                    href="pages_aluno/item.php?id=<?= (int) $item['id'] ?>"
                    data-disabled="<?= !($item['disponivel'] ?? true) ? '1' : '0' ?>"
                    onclick="if (this.dataset.disabled === '1') { event.preventDefault(); alert('Este item está indisponível para empréstimo.'); }"
                >

                    <?php if (!empty($item['img'])): ?>
                        <img class="card-img"
                             src="<?= htmlspecialchars($item['img']) ?>"
                             alt="<?= htmlspecialchars($item['nome']) ?>"
                             onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                        <div class="card-img-placeholder" style="display:none;">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1" width="48" height="48">
                                <rect x="7" y="7" width="10" height="10" rx="1"/>
                                <path d="M9 7V4M12 7V4M15 7V4M9 20v-3M12 20v-3M15 20v-3
                                         M4 9h3M4 12h3M4 15h3M17 9h3M17 12h3M17 15h3"/>
                            </svg>
                        </div>
                    <?php else: ?>
                        <div class="card-img-placeholder">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1" width="48" height="48">
                                <rect x="7" y="7" width="10" height="10" rx="1"/>
                                <path d="M9 7V4M12 7V4M15 7V4M9 20v-3M12 20v-3M15 20v-3
                                         M4 9h3M4 12h3M4 15h3M17 9h3M17 12h3M17 15h3"/>
                            </svg>
                        </div>
                    <?php endif; ?>

                    <div class="card-body">
                        <div class="card-name"><?= htmlspecialchars($item['nome']) ?></div>
                        <?php if (($item['disponivel'] ?? true)): ?>
                        <div class="card-stock"><?= (int)$item['estoque'] ?> <?= $item['estoque'] === 1 ? 'unidade para empréstimo' : 'unidades para empréstimo' ?></div>
                        <?php else: ?>
                        <div class="card-stock out">Indisponível</div>
                        <?php endif; ?>
                        <?php if (!empty($item['qtd_max_user']) && (int)$item['qtd_max_user'] > 0): ?>
                        <div class="card-stock" style="color:var(--texto-placeholder)">Máx. por usuário: <?= (int)$item['qtd_max_user'] ?> unid.</div>
                        <?php endif; ?>
                        <span class="btn-add-cart">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                            </svg>
                            <?= ($item['disponivel'] ?? true) ? 'Ver detalhes' : 'Indisponível' ?>
                        </span>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>

            <button type="button" class="carousel-btn next" hidden
                    onclick="scrollCarousel('carousel-<?= $categoria['id'] ?>', 1)"
                    aria-label="Próximo">&#8250;</button>
        </div>
    </section>
    <?php endif; ?>
    <?php endforeach; ?>
    <?php endif; ?>

</main>

<footer class="site-footer">
    <span>C.I.R.C.U.I.T.O.</span>
    <span style="color: var(--texto-auxiliar); font-size: 0.8rem;">• <?= htmlspecialchars($usuario_tipo_conta) ?></span>
    <a class="github-link" href="https://github.com/" target="_blank" rel="noopener noreferrer" aria-label="GitHub">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
            <path d="M12 2C6.48 2 2 6.58 2 12.23c0 4.52 2.87 8.35 6.84 9.71.5.1.68-.22.68-.5 0-.24-.01-1.03-.01-1.87-2.78.62-3.37-1.2-3.37-1.2-.45-1.18-1.11-1.49-1.11-1.49-.91-.64.07-.63.07-.63 1 .07 1.53 1.06 1.53 1.06.9 1.58 2.36 1.12 2.94.86.09-.67.35-1.12.64-1.38-2.22-.26-4.56-1.14-4.56-5.09 0-1.13.39-2.06 1.03-2.79-.1-.26-.45-1.31.1-2.74 0 0 .84-.28 2.75 1.07A9.3 9.3 0 0 1 12 6.98c.85 0 1.71.12 2.51.35 1.9-1.35 2.74-1.07 2.74-1.07.55 1.43.2 2.48.1 2.74.64.73 1.03 1.66 1.03 2.79 0 3.96-2.34 4.82-4.57 5.08.36.32.69.95.69 1.93 0 1.39-.01 2.5-.01 2.85 0 .27.18.6.69.5A10.24 10.24 0 0 0 22 12.23C22 6.58 17.52 2 12 2Z"/>
        </svg>
    </a>
</footer>

<script>
    function scrollCarousel(id, direction) {
        const track = document.getElementById(id);
        track.scrollBy({ left: direction * 272, behavior: 'smooth' });
    }

    document.querySelectorAll('.carousel-wrapper').forEach(wrapper => {
        const track = wrapper.querySelector('.carousel-track');
        const previous = wrapper.querySelector('.prev');
        const next = wrapper.querySelector('.next');
        const atualizarSetas = () => {
            const limite = Math.max(0, track.scrollWidth - track.clientWidth);
            previous.hidden = track.scrollLeft <= 2;
            next.hidden = limite <= 2 || track.scrollLeft >= limite - 2;
        };
        track.addEventListener('scroll', atualizarSetas, { passive: true });
        window.addEventListener('resize', atualizarSetas);
        window.addEventListener('pageshow', atualizarSetas);
        new ResizeObserver(atualizarSetas).observe(track);
        atualizarSetas();
    });
</script>

</body>
</html>
