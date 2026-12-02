<?php if ($db_ok): ?>
<dialog class="confirm-box calendario-pedidos" id="confirmModal" aria-labelledby="confirmTitulo">
    <h2 class="confirm-title" id="confirmTitulo">Datas do empréstimo</h2>
    <p class="confirm-desc" id="calendarioInstrucao">Escolha a retirada e a devolução. O laboratório avalia o pedido antes de confirmar.</p>

    <div class="calendario-selecao" id="calendarioSelecao">
        <button type="button" id="escolherRetirada" aria-pressed="true">
            <span>Retirada</span><strong id="dataRetiradaEscolhida">Escolher dia</strong>
        </button>
        <button type="button" id="escolherDevolucao" aria-pressed="false" disabled>
            <span>Devolução</span><strong id="dataDevolucaoEscolhida">Escolher dia</strong>
        </button>
    </div>

    <div class="calendario-navegacao">
        <button type="button" id="calendarioAnterior" aria-label="Mês anterior">‹</button>
        <select id="calendarioMes" aria-label="Mês">
            <?php foreach (['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'] as $mes => $nome): ?>
                <option value="<?= $mes ?>"><?= $nome ?></option>
            <?php endforeach; ?>
        </select>
        <select id="calendarioAno" aria-label="Ano">
            <?php for ($anoOpcao = 2024; $anoOpcao <= min(9999, (int) $hojeCalendario->format('Y') + 5); $anoOpcao++): ?>
                <option value="<?= $anoOpcao ?>"><?= $anoOpcao ?></option>
            <?php endfor; ?>
            <?php if ((int) $hojeCalendario->format('Y') + 5 < 9999): ?>
                <option value="mais">Mais anos…</option>
            <?php endif; ?>
        </select>
        <button type="button" id="calendarioProximo" aria-label="Próximo mês">›</button>
    </div>
    <div class="calendario-grade calendario-semana" aria-hidden="true">
        <span>Dom</span><span>Seg</span><span>Ter</span><span>Qua</span><span>Qui</span><span>Sex</span><span>Sáb</span>
    </div>
    <div class="calendario-grade" id="calendarioDias" aria-label="Dias do mês"></div>
    <div class="calendario-status">
        <p id="calendarioDuracao" aria-live="polite"></p>
        <button type="button" class="calendario-hoje" id="calendarioHoje" hidden>Ir para hoje</button>
    </div>
    <?php if ($historicoIndisponivel): ?>
        <p class="calendario-legenda">O histórico está indisponível neste momento.</p>
    <?php endif; ?>
    <section class="calendario-historico" id="calendarioDiaDetalhes" aria-label="Pedidos do dia" hidden>
        <div class="calendario-historico-conteudo">
            <h3 id="calendarioDiaTitulo"></h3>
            <ul id="calendarioDiaPedidos"></ul>
        </div>
    </section>

    <div id="calendarioMotivo" hidden>
        <label for="motivoPedido" class="confirm-label">Por que você deseja fazer este pedido? *</label>
        <textarea id="motivoPedido" class="confirm-textarea" rows="2" maxlength="1500" required></textarea>
    </div>
    <p class="confirm-hint error" id="confirmHint" role="alert" hidden></p>
    <div class="confirm-actions">
        <?php if ($permitirTestePrazo): ?>
            <button type="button" class="calendario-teste" id="calendarioTeste">Simular atraso</button>
        <?php endif; ?>
        <button type="button" class="btn-confirm-cancel" id="fecharCalendario">Cancelar</button>
        <button type="button" class="btn-confirm-submit" id="confirmarCalendario">Enviar pedido</button>
    </div>
</dialog>

<dialog class="confirm-box calendario-aviso" id="avisoPrazoLongo" aria-labelledby="avisoPrazoTitulo" aria-describedby="avisoPrazoTexto">
    <h2 class="confirm-title" id="avisoPrazoTitulo">Mais de duas semanas</h2>
    <p class="confirm-desc" id="avisoPrazoTexto">Empréstimos longos pedem cuidado redobrado. Escolha só o tempo de que você precisa e lembre-se de que outros estudantes também usam esses materiais.</p>
    <div class="confirm-actions">
        <button type="button" class="btn-confirm-cancel" id="reverPrazo" autofocus>Rever datas</button>
        <button type="button" class="btn-confirm-submit" id="aceitarPrazo">Manter prazo</button>
    </div>
</dialog>

<dialog class="confirm-box calendario-aviso" id="avisoEnvioPedido" aria-labelledby="avisoEnvioTitulo" aria-describedby="avisoEnvioTexto avisoEnvioPrazo">
    <h2 class="confirm-title" id="avisoEnvioTitulo">Enviar para o laboratório?</h2>
    <p class="confirm-desc" id="avisoEnvioTexto">O laboratorista pode aprovar ou recusar o pedido. Você recebe a decisão no painel de notificações.</p>
    <p class="confirm-desc" id="avisoEnvioPrazo">Se a retirada passar antes da aprovação, ela pode mudar. A data de devolução continua a mesma. Se o período vencer, será preciso fazer um novo pedido.</p>
    <label class="calendario-preferencia">
        <input type="checkbox" id="ocultarAvisoEnvio"> Não exibir mais neste navegador
    </label>
    <div class="confirm-actions">
        <button type="button" class="btn-confirm-cancel" id="reverEnvio" autofocus>Voltar</button>
        <button type="button" class="btn-confirm-submit" id="enviarAposAviso">Confirmar envio</button>
    </div>
</dialog>

<script id="calendarioPedidosDados" type="application/json"><?= json_encode(
    ['hoje' => $hojeCalendario->format('Y-m-d'), 'historico' => (object) $historicoCalendario],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
) ?></script>
<?php endif; ?>
