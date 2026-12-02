<?php
$pedidosExibidos = [];
foreach ($secao['linhas'] as $linha) {
    $pedidosExibidos[$linha['pedido']][] = $linha;
}
$pedidosExibidos = array_slice($pedidosExibidos, ($pagina - 1) * RELATORIOS_POR_PAGINA, RELATORIOS_POR_PAGINA);
?>
<?php if (!$pedidosExibidos): ?><p class="report-panel report-empty">Nenhum registro nesta página.</p><?php endif; ?>
<div class="report-list">
    <?php foreach ($pedidosExibidos as $numero => $linhas): ?>
        <?php $pedido = $linhas[0]; ?>
        <details class="report-panel report-order">
            <summary class="report-list-item">
                <span>
                    <strong>Pedido <?= $h($numero) ?></strong>
                    <small><?= $h($pedido['usuario']) ?> · Atualizado em <?= $h($pedido['atualizacao']) ?></small>
                </span>
                <span class="report-badge" data-status="<?= $h($pedido['status']) ?>"><?= $h($pedido['situacao']) ?></span>
                <span class="report-caret" aria-hidden="true"></span>
            </summary>
            <div class="report-order-detail">
                <dl class="report-dates">
                    <div><dt>Retirada registrada</dt><dd><?= $h($pedido['retirada']) ?></dd></div>
                    <div><dt>Prazo de devolução</dt><dd><?= $h($pedido['prevista']) ?></dd></div>
                    <div><dt>Devolução registrada</dt><dd><?= $h($pedido['devolucao']) ?></dd></div>
                </dl>
                <ul class="report-order-items" aria-label="Itens do pedido <?= $h($numero) ?>">
                    <?php foreach ($linhas as $item): ?>
                        <li>
                            <strong><?= $h($item['componente']) ?></strong>
                            <span>Qtd. <?= $h($item['quantidade']) ?></span>
                            <small><?= $h($item['categoria']) ?></small>
                            <small>Devolução · <?= $h($item['estado']) ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </details>
    <?php endforeach; ?>
</div>
