<?php
require_once '../includes/auth_check.php';
checkAccess(['estudante', 'admin']);

require_once '../../src/config/database.php';
require_once '../../src/services/pedidos_historico.php';
require_once '../../src/services/pedidos_limites.php';

$page_title = 'Meus pedidos';
require_once '../includes/header.php';

$pedidos = [];
$itensPorPedido = [];
$db_ok = false;
$ehEstudante = $_SESSION['auth_user']['perfil'] === 'estudante';
$somenteAtivos = ($_GET['filtro'] ?? ($ehEstudante ? 'ativos' : 'todos')) === 'ativos';

try {
	$pdo = db();
	$id_usuario = (int) ($_SESSION['auth_user']['id'] ?? $_SESSION['auth_user']['id_user'] ?? 0);

	if ($id_usuario > 0) {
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
		if (!empty($pedidoCols)) {
			$statusCol = in_array('status_pedido', $pedidoCols, true) ? 'status_pedido'
				: (in_array('status', $pedidoCols, true) ? 'status' : null);
			$numeroCol = in_array('numero_pedido', $pedidoCols, true) ? 'numero_pedido' : null;
			$dataCriacaoCol = in_array('data_criacao', $pedidoCols, true) ? 'data_criacao' : null;
			$dataAtualizacaoCol = in_array('data_atualizacao', $pedidoCols, true) ? 'data_atualizacao' : null;
			$devolucaoPrevistaCol = in_array('data_devolucao_prevista', $pedidoCols, true) ? 'data_devolucao_prevista' : null;

			if ($statusCol !== null) {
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

				$orderBy = $dataAtualizacaoCol !== null ? 'p.' . $dataAtualizacaoCol . ' DESC, p.id_pedido DESC' : 'p.id_pedido DESC';

				/* Verifica se coluna arquivado existe */
				$temArquivado = in_array('arquivado', $pedidoCols, true);
				$selectArquivado = $temArquivado ? 'COALESCE(p.arquivado, 0)' : '0';
				$whereArquivado = $temArquivado && !$somenteAtivos
					? 'AND (p.arquivado IS NULL OR p.arquivado = 0)'
					: '';
				$whereAtivos = $somenteAtivos ? "AND p.{$statusCol} " . PEDIDOS_STATUS_ABERTOS_SQL : '';

				$stmt = $pdo->prepare("
					SELECT
						p.id_pedido,
						{$selectNumero},
						{$selectStatus},
						{$selectData},
						{$selectArquivado} AS arquivado,
						" . ($devolucaoPrevistaCol !== null ? "p.{$devolucaoPrevistaCol}" : "NULL") . " AS data_devolucao_prevista
					FROM Pedido p
					WHERE p.id_user = :id_user {$whereArquivado} {$whereAtivos}
					ORDER BY {$orderBy}
				");
				$stmt->execute(['id_user' => $id_usuario]);
				$pedidos = $stmt->fetchAll();
				if (!empty($pedidos)) {
					$itensPorPedido = pedidoResumoItensLote($pdo, array_column($pedidos, 'id_pedido'));
				}
			}
		}
	}

	$db_ok = true;
} catch (Throwable) {
	/* BD indisponível */
}

?>

<style>
	.main {
		padding: 40px 40px 80px;
		max-width: 1100px;
		margin: 0 auto;
	}

	.page-header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		margin-bottom: 30px;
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
	.btn-back svg { width: 20px; height: 20px; }

	.pedidos-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 12px 20px; margin-bottom: 20px; }
	.pedidos-filtro { display: inline-flex; align-items: center; gap: 3px; padding: 4px; border: 1px solid var(--borda-controle); border-radius: 999px; background: var(--bg-controle); }
	.pedidos-filtro a { padding: 7px 15px; border-radius: 999px; color: var(--texto-secundario); text-decoration: none; font-size: .86rem; font-weight: 650; }
	.pedidos-filtro a[aria-current] { color: var(--texto-acao-primaria); background: var(--bg-acao-primaria); }
	.pedidos-filtro a:focus-visible, .pedidos-vagas-link:focus-visible { outline: 2px solid var(--texto-info-icone); outline-offset: 3px; }
	.pedidos-vagas-link { color: var(--texto-secundario); font-size: .87rem; font-weight: 600; text-underline-offset: 3px; }
	.pedidos-toolbar .link-arquivados { margin: 0 0 0 auto; }

	.pedidos-list {
		display: flex;
		flex-direction: column;
		gap: 14px;
	}

	.pedido-card {
		background-color: var(--bg-superficie);
		border: 1px solid var(--borda-padrao);
		border-radius: 16px;
		padding: 20px 24px;
		display: flex;
		flex-direction: column;
		gap: 14px;
	}

	.pedido-card-topo {
		display: flex;
		align-items: flex-start;
		justify-content: space-between;
		gap: 12px;
	}

	.pedido-titulo-wrap {
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 8px;
		min-width: 0;
	}

	.pedido-numero {
		font-size: 1.12rem;
		font-weight: 700;
		color: var(--texto-principal);
		line-height: 1.3;
		overflow-wrap: anywhere;
	}

	.pedido-extras {
		padding: 2px 9px;
		border-radius: 999px;
		background-color: var(--bg-controle);
		border: 1px solid var(--borda-controle);
		color: var(--texto-secundario);
		font-size: 0.74rem;
		font-weight: 600;
		white-space: nowrap;
	}

	.pedido-codigo {
		padding: 4px 10px;
		border-radius: 999px;
		background-color: var(--bg-controle);
		border: 1px solid var(--borda-controle);
		color: var(--texto-secundario);
		font-size: 0.76rem;
		font-weight: 700;
		white-space: nowrap;
		flex-shrink: 0;
	}

	.pedido-card-base {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 16px;
		flex-wrap: wrap;
	}

	.pedido-meta {
		font-size: 0.84rem;
		color: var(--texto-secundario);
	}

	.pedido-prazo {
		font-size: 0.88rem;
		color: var(--texto-medio);
		font-weight: 600;
		margin-bottom: 4px;
	}

	.pedido-atualizacao {
		font-size: 0.78rem;
		color: var(--texto-suave);
	}

	.pedido-actions {
		display: flex;
		align-items: center;
		gap: 12px;
		flex-shrink: 0;
	}

	.status-badge {
		padding: 8px 14px;
		border-radius: 8px;
		font-size: 0.8rem;
		font-weight: 700;
		white-space: nowrap;
	}

	.status-badge.enviado { background-color: var(--status-enviado-bg); color: var(--status-enviado-texto); }
	.status-badge.em-separacao { background-color: var(--status-separacao-bg); color: var(--status-separacao-texto); }
	.status-badge.pronto-para-retirada { background-color: var(--status-pronto-bg); color: var(--status-pronto-texto); }
	.status-badge.em-andamento { background-color: var(--status-andamento-bg); color: var(--status-andamento-texto); }
	.status-badge.finalizado { background-color: var(--status-finalizado-bg); color: var(--status-finalizado-texto); }
	.status-badge.cancelado { background-color: var(--status-cancelado-bg); color: var(--status-cancelado-texto); }

	.btn-ver {
		padding: 10px 16px;
		border-radius: 10px;
		border: 1px solid var(--borda-controle);
		background-color: var(--bg-controle);
		color: var(--texto-principal);
		text-decoration: none;
		font-size: 0.86rem;
		font-weight: 600;
		transition: background-color 0.15s;
	}

	.btn-ver:hover { background-color: var(--bg-controle-hover); }

	.btn-ver.disabled,
	.btn-arquivar.disabled {
		opacity: 0.45;
		cursor: not-allowed;
		pointer-events: none;
	}

	.btn-bloqueio {
		padding: 8px 10px;
		border-radius: 8px;
		border: 1px solid var(--borda-erro);
		background-color: var(--bg-erro-card);
		color: var(--texto-erro);
		font-size: 0.74rem;
		font-weight: 700;
		white-space: nowrap;
	}

	.btn-arquivar {
		width: 40px;
		height: 40px;
		border-radius: 10px;
		border: 1px solid var(--borda-controle);
		background-color: var(--bg-controle);
		color: var(--texto-secundario);
		cursor: pointer;
		display: flex;
		align-items: center;
		justify-content: center;
		flex-shrink: 0;
		transition: background-color 0.15s, color 0.15s, border-color 0.15s;
	}

	.btn-arquivar svg { width: 18px; height: 18px; pointer-events: none; }
	.btn-arquivar:hover { background-color: var(--bg-arquivar-hover); border-color: var(--cor-arquivar); color: var(--cor-arquivar); }
	.btn-arquivar[title]:hover::after {
		content: attr(title);
		position: absolute;
		bottom: calc(100% + 6px);
		right: 0;
		background: var(--bg-superficie-tabela);
		border: 1px solid var(--borda-controle);
		color: var(--texto-principal);
		font-size: 0.75rem;
		padding: 4px 8px;
		border-radius: 6px;
		white-space: nowrap;
		pointer-events: none;
	}

	.pedido-actions { position: relative; }

	.link-arquivados {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		color: var(--texto-suave);
		font-size: 0.84rem;
		text-decoration: none;
		transition: color 0.15s;
		margin-bottom: 24px;
	}

	.link-arquivados:hover { color: var(--texto-principal); }
	.link-arquivados svg { width: 16px; height: 16px; }

	.pedido-card.arquivando {
		opacity: 0;
		transform: translateX(20px);
		transition: opacity 0.3s ease, transform 0.3s ease;
	}

	.empty-state {
		text-align: center;
		padding: 64px 0;
		color: var(--texto-auxiliar);
		font-size: 1rem;
	}

	.db-error {
		background-color: var(--bg-erro-sutil);
		border: 1px solid var(--borda-erro);
		border-radius: 16px;
		padding: 36px;
		text-align: center;
		color: var(--texto-secundario);
	}

	.db-error h2 { color: var(--cor-erro); margin-bottom: 8px; }

	@media (max-width: 720px) {
		.main { padding: 24px 16px 60px; }
		.page-title { font-size: clamp(1.75rem, 7.5vw, 2.2rem); }
		.pedido-card { padding: 18px 16px; gap: 12px; }
		.pedido-card-base { flex-direction: column; align-items: stretch; gap: 12px; }
		.pedido-actions { width: 100%; flex-wrap: wrap; justify-content: flex-start; gap: 8px; }
		.pedido-actions .btn-ver { margin-left: auto; }
	}
</style>
</head>
<body>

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

<main class="main">
	<div class="page-header">
		<h1 class="page-title">Meus pedidos</h1>
		<a href="../index.php" class="btn-back" aria-label="Voltar">
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
				 stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
				<polyline points="15 18 9 12 15 6"/>
			</svg>
		</a>
	</div>

	<div class="pedidos-toolbar">
		<nav class="pedidos-filtro" aria-label="Filtrar pedidos">
			<a href="./verpedidos.php?filtro=ativos"<?= $somenteAtivos ? ' aria-current="page"' : '' ?>>Ativos</a>
			<a href="./verpedidos.php?filtro=todos"<?= !$somenteAtivos ? ' aria-current="page"' : '' ?>>Todos</a>
		</nav>
		<?php if ($ehEstudante): ?>
			<a href="../perfil.php?aba=vagas#pedidosPerfil" class="pedidos-vagas-link">Ver vagas</a>
		<?php endif; ?>
		<a href="./arquivados.php" class="link-arquivados">
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
			     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
				<polyline points="21 8 21 21 3 21 3 8"/>
				<rect x="1" y="3" width="22" height="5"/>
				<line x1="10" y1="12" x2="14" y2="12"/>
			</svg>
			Ver pedidos arquivados
		</a>
	</div>

	<?php if (!$db_ok): ?>
	<div class="db-error">
		<h2>Banco de dados indisponível</h2>
		<p>Não foi possível carregar seus pedidos no momento.</p>
	</div>

	<?php elseif (empty($pedidos)): ?>
	<p class="empty-state"><?= $somenteAtivos ? 'Você ainda não tem pedidos ativos.' : 'Você ainda não possui pedidos realizados.' ?></p>

	<?php else: ?>
	<div class="pedidos-list">
		<?php foreach ($pedidos as $p):
			$idPed = (int) $p['id_pedido'];
			$status = (string) ($p['status_pedido'] ?? 'pendente');
			$statusInfo = pedidoStatusInfo($status, 'estudante');
			$emAtrasoAluno = pedidoEstaEmAtraso($status, $p['data_devolucao_prevista'] ?? null);
			$numFmt = sprintf('%03d', (int) ($p['numero_pedido'] ?? 0));
			$resumoItem = $itensPorPedido[$idPed] ?? null;
			$tituloPedido = ($resumoItem && $resumoItem['titulo'] !== '') ? $resumoItem['titulo'] : ('Pedido #' . $numFmt);
			$extrasPedido = $resumoItem['extras'] ?? '';
			$resumoCompleto = $resumoItem['resumo_completo'] ?? $tituloPedido;
			$statusNorm = mb_strtolower(trim($status));
			$pedidoEncerrado = in_array($statusNorm, ['finalizado', 'devolvido', 'negado', 'cancelado'], true);
			$pedidoPendente = in_array($statusNorm, ['pendente', 'enviado'], true);
			$semanasRestantesTxt = 'Previsão de devolução: —';
			$dataPrevistaRaw = trim((string) ($p['data_devolucao_prevista'] ?? ''));
			if ($dataPrevistaRaw !== '') {
				try {
					$hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
					$dataPrevista = new DateTimeImmutable($dataPrevistaRaw, new DateTimeZone('America/Sao_Paulo'));
					$dataBr = $dataPrevista->format('d/m/Y');
					$diasRestantes = (int) $hoje->diff($dataPrevista)->format('%r%a');
					if ($pedidoEncerrado) {
						$semanasRestantesTxt = 'Devolução prevista: ' . $dataBr;
					} elseif ($emAtrasoAluno || $diasRestantes < 0) {
						$atrasoDias = abs($diasRestantes);
						$semanasRestantesTxt = $atrasoDias > 0
							? 'Em atraso há ' . $atrasoDias . ' ' . ($atrasoDias === 1 ? 'dia' : 'dias') . ' (prevista: ' . $dataBr . ')'
							: 'Devolução em atraso (prevista: ' . $dataBr . ')';
					} elseif ($pedidoPendente) {
						$semanasRestantesTxt = 'Devolução solicitada para: ' . $dataBr;
					} elseif ($diasRestantes === 0) {
						$semanasRestantesTxt = 'Devolução prevista para hoje (' . $dataBr . ')';
					} elseif ($diasRestantes === 1) {
						$semanasRestantesTxt = 'Falta 1 dia para a devolução (' . $dataBr . ')';
					} else {
						$semanasRestantesTxt = 'Faltam ' . $diasRestantes . ' dias para a devolução (' . $dataBr . ')';
					}
				} catch (Throwable) {
					$semanasRestantesTxt = 'Previsão de devolução: —';
				}
			} elseif ($pedidoEncerrado) {
				$semanasRestantesTxt = 'Pedido encerrado';
			}
		?>
		<div class="pedido-card" id="pedido-<?= $idPed ?>">
			<div class="pedido-card-topo">
				<div class="pedido-titulo-wrap">
					<p class="pedido-numero" title="<?= htmlspecialchars($resumoCompleto) ?>"><?= htmlspecialchars($tituloPedido) ?></p>
					<?php if ($extrasPedido !== ''): ?>
					<span class="pedido-extras"><?= htmlspecialchars($extrasPedido) ?></span>
					<?php endif; ?>
					<?php if ($p['arquivado']): ?>
					<span class="pedido-extras">Arquivado</span>
					<?php endif; ?>
				</div>
				<span class="pedido-codigo">Pedido #<?= htmlspecialchars($numFmt) ?></span>
			</div>

			<div class="pedido-card-base">
				<div>
					<p class="pedido-prazo"><?= htmlspecialchars($semanasRestantesTxt) ?></p>
					<p class="pedido-atualizacao">Última atualização do pacote: <?= htmlspecialchars($p['data_fmt'] ?? '—') ?></p>
				</div>

				<div class="pedido-actions">
					<?php if ($emAtrasoAluno): ?>
					<span class="status-badge em-andamento">Devolução pendente</span>
					<span class="status-badge cancelado">Em atraso</span>
					<?php else: ?>
					<span class="status-badge <?= htmlspecialchars($statusInfo['class']) ?>">
						<?= htmlspecialchars($statusInfo['label']) ?>
					</span>
					<?php endif; ?>
					<a href="./pedido.php?id=<?= $idPed ?>" class="btn-ver">Ver detalhes</a>
					<?php if (!$p['arquivado'] && $pedidoEncerrado): ?>
					<button class="btn-arquivar"
							title="Arquivar pedido"
							onclick="arquivarPedido(this, <?= $idPed ?>)">
						<!-- Ícone fichário / caixa de arquivo -->
						<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
							 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
							<polyline points="21 8 21 21 3 21 3 8"/>
							<rect x="1" y="3" width="22" height="5"/>
							<line x1="10" y1="12" x2="14" y2="12"/>
						</svg>
					</button>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
</main>

<script>
	async function arquivarPedido(btn, id) {
		btn.disabled = true;
		const fd = new FormData();
		fd.append('id', id);
		fd.append('acao', 'arquivar');

		const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
		const res  = await fetch('../api/pedido_arquivar.php', {
			method: 'POST',
			headers: { 'X-CSRF-Token': csrfToken, Accept: 'application/json' },
			body: fd,
		});
		const data = await res.json();

		if (!data.ok) {
			if (data.erro) alert(data.erro);
			btn.disabled = false;
			return;
		}
		if (<?= $somenteAtivos ? 'true' : 'false' ?>) {
			window.location.reload();
			return;
		}

		const card = document.getElementById('pedido-' + id);
		card.classList.add('arquivando');
		card.addEventListener('transitionend', () => card.remove(), { once: true });
	}
</script>
</body>
</html>
