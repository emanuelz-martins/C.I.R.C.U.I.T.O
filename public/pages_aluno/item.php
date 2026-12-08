<?php
require_once '../includes/auth_check.php';
checkAccess(['estudante', 'admin']);

require_once '../../src/config/database.php';
require_once '../includes/pre_bloqueio_aluno.php';
require_once '../../src/services/carrinho.php';
require_once '../../src/services/estoque.php';
require_once '../../src/services/componente_descricao.php';

$csrfCarrinho = $_SESSION['csrf_carrinho'] ??= bin2hex(random_bytes(32));
if ($_SESSION['auth_user']['perfil'] === 'estudante') {
    carrinhoNavegador();
}

/* ══════════════════════════════════════════════════════════
   Busca o componente pelo id_comp passado via GET (?id=X)
   Tabelas: Componente (JOIN Categoria)
══════════════════════════════════════════════════════════ */
$id_comp = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id_comp || $id_comp <= 0) {
    header('Location: ../index.php');
    exit;
}

$item  = null;
$db_ok = false;
$alunoPreBloqueado = false;

try {
    $pdo = db();
    garantirColunaEspecificacoes($pdo);
    $idUsuario = (int) ($_SESSION['auth_user']['id'] ?? $_SESSION['auth_user']['id_user'] ?? 0);
    $statusPreBloqueio = aluno_pre_bloqueio_status($pdo, $idUsuario);
    $alunoPreBloqueado = ($statusPreBloqueio['pre_bloqueado'] ?? false) === true;

    $stmt = $pdo->prepare('
        SELECT
            c.id_comp,
            c.nome,
            c.descricao,
            c.especificacoes,
            c.qtd_disponivel,
            c.qtd_max_user,
            c.nivel_minimo,
            c.status_atual,
            c.imagem_url,
            cat.nome AS categoria_nome
        FROM Componente c
        JOIN Categoria cat ON cat.id_cat = c.id_cat
        WHERE c.id_comp = :id
        LIMIT 1
    ');
    $stmt->execute(['id' => $id_comp]);
    $item  = $stmt->fetch();
    $db_ok = true;
} catch (Throwable) {
    /* BD indisponível – a página exibe mensagem de erro adequada */
}

if ($db_ok && !$item) {
    /* Componente não encontrado */
    header('Location: ../index.php');
    exit;
}

$page_title = $item ? htmlspecialchars($item['nome']) : 'Item';
require_once '../includes/header.php';
?>

<style>
    /* ══════════════════════════════════════════
       CONTEÚDO
    ══════════════════════════════════════════ */
    .main {
        padding: 40px 48px 80px;
        max-width: 1200px;
        margin: 0 auto;
    }

    /* ── Cabeçalho da página ──────────────── */
    .page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 36px;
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
        flex-shrink: 0;
        transition: background-color 0.15s;
    }

    .btn-back:hover { background-color: var(--bg-controle-hover); }
    .btn-back svg { width: 20px; height: 20px; }

    /* ── Card principal do item ───────────── */
    .item-card {
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-padrao);
        border-radius: 20px;
        padding: 28px;
        display: grid;
        grid-template-columns: 420px 1fr;
        gap: 48px;
        align-items: start;
    }

    /* ── Bloco de imagem ──────────────────── */
    .item-img-wrap {
        display: flex;
        flex-direction: column;
        gap: 24px;
    }

    .item-img {
        width: 100%;
        aspect-ratio: 4/3;
        object-fit: contain;
        padding: 16px;
        border-radius: 12px;
        background-color: var(--bg-midia);
        display: block;
    }

    .item-img-placeholder {
        width: 100%;
        aspect-ratio: 4/3;
        background-color: var(--bg-midia);
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--icone-vazio);
    }

    /* ── Especificações técnicas + Descrição completa ── */
    .item-detalhes {
        grid-column: 1 / -1;
        border-top: 1px solid var(--borda-padrao);
        padding-top: 26px;
    }

    .item-detalhes-grid {
        display: grid;
        grid-template-columns: minmax(260px, 0.95fr) minmax(0, 1.35fr);
        gap: 32px;
        align-items: start;
    }

    .item-detalhes-grid.unico {
        grid-template-columns: 1fr;
    }

    .detalhe-bloco h3 {
        font-size: 0.78rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: var(--texto-secundario);
        margin: 0 0 14px;
    }

    .specs-aluno-lista {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .specs-aluno-lista li {
        display: flex;
        align-items: flex-start;
        gap: 10px;
        padding: 10px 14px;
        border-radius: 10px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
        font-size: 0.9rem;
        color: var(--texto-principal);
        line-height: 1.45;
        word-break: break-word;
    }

    .specs-aluno-seta {
        color: var(--texto-auxiliar);
        font-weight: 700;
        flex-shrink: 0;
        user-select: none;
    }

    .descricao-geral-texto {
        font-size: 0.95rem;
        color: var(--texto-medio);
        line-height: 1.7;
        padding: 14px 18px;
        border-radius: 12px;
        background-color: var(--bg-subpainel);
        border: 1px solid var(--borda-padrao);
        word-break: break-word;
    }

    /* ── Bloco de informações (lado direito) ─ */
    .item-info {
        display: flex;
        flex-direction: column;
        padding-top: 8px;
    }

    .item-categoria {
        font-size: 0.85rem;
        color: var(--texto-secundario);
        margin-bottom: 8px;
        text-align: right;
    }

    .item-nome {
        font-size: 2.2rem;
        font-weight: 800;
        color: var(--texto-principal);
        line-height: 1.15;
        text-align: right;
        margin-bottom: 18px;
    }

    .item-estoque {
        font-size: 0.9rem;
        color: var(--texto-secundario);
        text-align: right;
        margin-bottom: 20px;
    }

    .item-estoque strong {
        color: var(--texto-principal);
    }

    /* ── Seletor de quantidade ────────────── */
    .qty-row {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 0;
        margin-bottom: 20px;
    }

    .qty-btn {
        width: 38px;
        height: 38px;
        background-color: var(--bg-controle);
        border: 1px solid var(--borda-controle);
        color: var(--texto-principal);
        font-size: 1.1rem;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: background-color 0.15s;
        user-select: none;
    }

    .qty-btn.minus { border-radius: 8px 0 0 8px; }
    .qty-btn.plus  { border-radius: 0 8px 8px 0; }
    .qty-btn:hover { background-color: var(--bg-controle-ativo); }

    .qty-input {
        width: 52px;
        height: 38px;
        background-color: var(--bg-controle);
        border-top: 1px solid var(--borda-controle);
        border-bottom: 1px solid var(--borda-controle);
        border-left: none;
        border-right: none;
        color: var(--texto-principal);
        font-size: 1rem;
        font-weight: 600;
        text-align: center;
        outline: none;
    }

    /* Remove setas do input number */
    .qty-input::-webkit-outer-spin-button,
    .qty-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    .qty-input[type=number] { -moz-appearance: textfield; }

    /* ── Botão adicionar ao carrinho ──────── */
    .btn-cart {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 12px;
        width: 100%;
        padding: 16px;
        background-color: var(--bg-acao-primaria);
        border: none;
        border-radius: 10px;
        color: var(--texto-acao-primaria);
        font-size: 1rem;
        font-weight: 700;
        cursor: pointer;
        text-decoration: none;
        transition: background-color 0.15s, opacity 0.15s;
        margin-top: auto;
    }

    .btn-cart:hover { background-color: var(--bg-acao-primaria-hover); }

    .btn-cart:disabled {
        opacity: 0.4;
        cursor: not-allowed;
    }

    .btn-cart svg { width: 20px; height: 20px; flex-shrink: 0; }

    /* ── Badge de indisponível ────────────── */
    .badge-indisponivel {
        display: inline-block;
        background-color: var(--bg-erro-badge);
        color: var(--texto-erro);
        font-size: 0.78rem;
        font-weight: 700;
        padding: 4px 12px;
        border-radius: 20px;
        text-align: right;
        align-self: flex-end;
        margin-bottom: 16px;
    }

    /* ── Erro de BD ───────────────────────── */
    .db-error {
        background-color: var(--bg-superficie);
        border: 1px solid var(--borda-erro-sutil);
        border-radius: 16px;
        padding: 48px;
        text-align: center;
        color: var(--texto-secundario);
    }

    .db-error h2 { color: var(--cor-erro); margin-bottom: 8px; }

    /* ── Responsivo ───────────────────────── */
    @media (max-width: 900px) {
        .main { padding: 28px 20px 60px; }
        .item-card { grid-template-columns: 1fr; gap: 28px; }
        .item-categoria, .item-nome, .item-estoque { text-align: left; }
        .qty-row { justify-content: flex-start; }
        .page-title { font-size: 2rem; }
        .item-detalhes-grid { grid-template-columns: 1fr; gap: 22px; }
    }
</style>
</head>
<body>

<!-- ══════════════════ NAVBAR ══════════════════ -->
<nav class="navbar">

    <a href="../index.php" class="nav-logo">C.I.R.C.U.I.T.O.</a>

    <form class="nav-search" action="../index.php" method="GET">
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

        <a href="./carrinho.php" class="nav-action-btn">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
            </svg>
            Carrinho
        </a>

        <a href="./verpedidos.php" class="nav-action-btn">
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
                <?php require __DIR__ . '/../includes/menu_perfil.php'; ?>
                <?php require __DIR__ . '/../includes/menu_notificacoes.php'; ?>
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

    <!-- Cabeçalho -->
    <div class="page-header">
        <h1 class="page-title">Detalhamento do item</h1>
        <a href="javascript:history.back()" class="btn-back" aria-label="Voltar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="15 18 9 12 15 6"/>
            </svg>
        </a>
    </div>

    <?php if (!$db_ok): ?>
    <!-- Erro de conexão com o banco -->
    <div class="db-error">
        <h2>Banco de dados indisponível</h2>
        <p>Não foi possível carregar os dados do componente. Verifique a conexão com o MySQL.</p>
    </div>

    <?php else: ?>
    <?php
        $especificacoesLista = array_slice(especificacoesParaLista($item['especificacoes'] ?? ''), 0, ESPECIFICACOES_MAX_LINHAS);
        $descricaoCompleta = normalizarDescricaoCompleta($item['descricao'] ?? '');
        $temSpecs = !empty($especificacoesLista);
        $temDescCompleta = ($descricaoCompleta !== '');
    ?>
    <!-- Card do item -->
    <div class="item-card">

        <!-- Coluna esquerda: imagem -->
        <div class="item-img-wrap">

            <?php $itemImgResolvida = resolverUrlImagem($item['imagem_url'] ?? ''); ?>
            <?php if ($itemImgResolvida !== ''): ?>
                <img
                    class="item-img"
                    src="<?= htmlspecialchars($itemImgResolvida) ?>"
                    alt="<?= htmlspecialchars($item['nome']) ?>"
                    onerror="this.style.display='none';this.nextElementSibling.style.display='flex';"
                >
                <div class="item-img-placeholder" style="display:none;">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1" width="72" height="72">
                        <rect x="7" y="7" width="10" height="10" rx="1"/>
                        <path d="M9 7V4M12 7V4M15 7V4
                                 M9 20v-3M12 20v-3M15 20v-3
                                 M4 9h3M4 12h3M4 15h3
                                 M17 9h3M17 12h3M17 15h3"/>
                    </svg>
                </div>
            <?php else: ?>
                <div class="item-img-placeholder">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="1" width="72" height="72">
                        <rect x="7" y="7" width="10" height="10" rx="1"/>
                        <path d="M9 7V4M12 7V4M15 7V4
                                 M9 20v-3M12 20v-3M15 20v-3
                                 M4 9h3M4 12h3M4 15h3
                                 M17 9h3M17 12h3M17 15h3"/>
                    </svg>
                </div>
            <?php endif; ?>

        </div>

        <!-- Coluna direita: informações e ação -->
        <div class="item-info">

            <p class="item-categoria"><?= htmlspecialchars($item['categoria_nome']) ?></p>
            <h2 class="item-nome"><?= htmlspecialchars($item['nome']) ?></h2>

            <?php
            $qtd_estoque = estoqueEmprestavel($item);
            $disponivel = $qtd_estoque > 0;
            
            $qtd_max_user = (int) ($item['qtd_max_user'] ?? 0);
            $qtd_max = $qtd_max_user > 0 ? min($qtd_max_user, $qtd_estoque) : $qtd_estoque;
            $qtd_max = max(1, $qtd_max);
            ?>

            <?php if (!$disponivel): ?>
                <span class="badge-indisponivel">Indisponível</span>
            <?php endif; ?>

            <p class="item-estoque">
                Disponíveis para empréstimo <strong><?= $qtd_estoque ?></strong>
            </p>

            <!-- Seletor de quantidade -->
            <div class="qty-row">
                <button class="qty-btn minus" type="button"
                        onclick="changeQty(-1, <?= $qtd_max ?>)"
                        aria-label="Diminuir quantidade"
                        <?= !$disponivel ? 'disabled' : '' ?>>–</button>
                <input
                    id="qty"
                    class="qty-input"
                    type="number"
                    min="1"
                    max="<?= $qtd_max ?>"
                    value="1"
                    readonly
                    aria-label="Quantidade"
                >
                <button class="qty-btn plus" type="button"
                        onclick="changeQty(1, <?= $qtd_max ?>)"
                        aria-label="Aumentar quantidade"
                        <?= !$disponivel ? 'disabled' : '' ?>>+</button>
            </div>

            <?php if ($alunoPreBloqueado): ?>
                <div role="alert" style="background-color:var(--bg-erro-card);border:1px solid var(--borda-erro);border-radius:12px;padding:12px 14px;color:var(--texto-erro);font-size:0.84rem;line-height:1.45;text-align:left;width:100%;">
                    <strong>Conta bloqueada para novos pedidos.</strong>
                    Regularize sua pendência ou <a href="./notificacoes.php" style="color:inherit;text-decoration:underline;font-weight:700;">verifique suas notificações</a>.
                </div>
            <?php endif; ?>

            <!-- Botão adicionar ao carrinho -->
            <button
                class="btn-cart"
                id="btnCart"
                onclick="addToCart(<?= (int) $item['id_comp'] ?>)"
                <?= (!$disponivel || $alunoPreBloqueado) ? 'disabled' : '' ?>
            >
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                    <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                </svg>
                <?= $alunoPreBloqueado ? 'Bloqueado para novos pedidos' : 'Adicionar ao carrinho' ?>
            </button>

        </div>

        <?php if ($temSpecs || $temDescCompleta): ?>
        <section class="item-detalhes" aria-label="Especificações técnicas e descrição completa">
            <div class="item-detalhes-grid<?= ($temSpecs && $temDescCompleta) ? '' : ' unico' ?>">
                <?php if ($temSpecs): ?>
                <div class="detalhe-bloco">
                    <h3>Especificações técnicas</h3>
                    <ul class="specs-aluno-lista">
                        <?php foreach ($especificacoesLista as $linha): ?>
                            <li>
                                <span class="specs-aluno-seta" aria-hidden="true">→</span>
                                <span><?= htmlspecialchars($linha) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($temDescCompleta): ?>
                <div class="detalhe-bloco">
                    <h3>Descrição completa</h3>
                    <div class="descricao-geral-texto"><?= nl2br(htmlspecialchars($descricaoCompleta)) ?></div>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
    <?php endif; ?>

</main>

</body>

<script>
    const alunoPreBloqueado = <?= $alunoPreBloqueado ? 'true' : 'false' ?>;

    /* ── Controle de quantidade ─────────────── */
    function changeQty(delta, max) {
        const input = document.getElementById('qty');
        let val = parseInt(input.value, 10) + delta;
        if (val < 1)   val = 1;
        if (val > max) val = max;
        input.value = val;
    }

    /* ── Adicionar ao carrinho ──────────────── */
    function addToCart(idComp) {
        if (alunoPreBloqueado) {
            return;
        }

        const qty = parseInt(document.getElementById('qty').value, 10);
        const btn = document.getElementById('btnCart');

        btn.disabled = true;
        btn.textContent = 'Adicionando…';

        fetch('../api/carrinho_add.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': <?= json_encode($csrfCarrinho) ?> },
            body: JSON.stringify({ id_comp: idComp, quantidade: qty }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.ok) {
                btn.innerHTML = `
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"
                         width="20" height="20">
                        <polyline points="20 6 9 17 4 12"/>
                    </svg>
                    Adicionado!`;
                setTimeout(() => {
                    btn.disabled = false;
                    btn.innerHTML = `
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                             width="20" height="20">
                            <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                        </svg>
                        Adicionar ao carrinho`;
                }, 2000);
            } else {
                alert(data.mensagem ?? 'Não foi possível adicionar ao carrinho.');
                btn.disabled = false;
                btn.textContent = 'Adicionar ao carrinho';
            }
        })
        .catch(() => {
            alert('Erro de comunicação. Tente novamente.');
            btn.disabled = false;
            btn.textContent = 'Adicionar ao carrinho';
        });
    }
</script>
</html>
