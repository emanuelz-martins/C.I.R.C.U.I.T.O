<?php if ($db_ok): ?>
<dialog class="confirm-box calendario-pedidos" id="confirmModal" aria-labelledby="confirmTitulo">
    <div class="pedido-modal-head">
        <div class="pedido-modal-head-text">
            <h2 class="confirm-title" id="confirmTitulo">Motivo do pedido</h2>
            <p class="confirm-desc" id="calendarioInstrucao">Explique brevemente como você pretende usar os materiais solicitados.</p>
        </div>
        <button type="button" class="pedido-modal-close" id="fecharModalX" aria-label="Fechar">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
            </svg>
        </button>
    </div>

    <!-- Barra de etapas (somente no fluxo de envio do pedido) -->
    <nav class="pedido-stepper" id="pedidoStepper" aria-label="Etapas do pedido">
        <button type="button" class="stepper-item ativo" data-passo="1" aria-current="step">
            <span class="stepper-num" aria-hidden="true">1</span>
            <span class="stepper-label">Motivo</span>
        </button>
        <span class="stepper-linha" aria-hidden="true"><span></span></span>
        <button type="button" class="stepper-item" data-passo="2" disabled>
            <span class="stepper-num" aria-hidden="true">2</span>
            <span class="stepper-label">Datas</span>
        </button>
        <span class="stepper-linha" aria-hidden="true"><span></span></span>
        <button type="button" class="stepper-item" data-passo="3" disabled>
            <span class="stepper-num" aria-hidden="true">3</span>
            <span class="stepper-label">Resumo</span>
        </button>
    </nav>

    <!-- ══ ETAPA 1: MOTIVO DO PEDIDO ══ -->
    <section class="pedido-etapa" id="etapaMotivo">
        <div class="motivo-resumo-chip" id="motivoResumoCarrinho">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                <polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>
            </svg>
            <span id="motivoResumoTexto">Itens selecionados</span>
        </div>

        <div id="calendarioMotivo" class="motivo-campo-wrap">
            <label for="motivoPedido" class="confirm-label">Por que você deseja fazer este pedido? *</label>
            <textarea
                id="motivoPedido"
                class="confirm-textarea"
                rows="4"
                maxlength="1500"
                placeholder="Ex.: Montagem de circuito para a disciplina de Eletrônica, projeto integrador, testes em bancada..."
                required
            ></textarea>
            <div class="motivo-meta">
                <span>Essa justificativa ajuda o laboratorista a avaliar seu pedido.</span>
                <span class="motivo-contador" id="motivoContador">0/1500</span>
            </div>
        </div>
    </section>

    <!-- ══ ETAPA 2: DATAS NO CALENDÁRIO (e modo Histórico) ══ -->
    <section class="pedido-etapa" id="etapaDatas" hidden>
        <div class="calendario-selecao" id="calendarioSelecao">
            <button type="button" class="data-card" id="escolherRetirada" aria-pressed="true">
                <span class="data-card-topo">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/>
                        <line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                    Retirada
                </span>
                <strong id="dataRetiradaEscolhida">Escolher dia</strong>
                <small id="dataRetiradaSemana">Selecione no calendário</small>
            </button>

            <span class="data-card-seta" aria-hidden="true">→</span>

            <button type="button" class="data-card" id="escolherDevolucao" aria-pressed="false" disabled>
                <span class="data-card-topo">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="9 14 4 9 9 4"/><path d="M20 20v-7a4 4 0 0 0-4-4H4"/>
                    </svg>
                    Devolução
                </span>
                <strong id="dataDevolucaoEscolhida">Escolher dia</strong>
                <small id="dataDevolucaoSemana">Após a retirada</small>
            </button>
        </div>

        <div class="calendario-painel">
            <div class="calendario-navegacao">
                <button type="button" class="cal-nav-btn" id="calendarioAnterior" aria-label="Mês anterior">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
                </button>

                <button type="button" class="cal-periodo-btn" id="calendarioPeriodoBtn" aria-expanded="false" aria-controls="calendarioSeletorRapido" title="Clique para escolher outro mês ou ano">
                    <span id="calendarioPeriodoTexto">Dezembro 2026</span>
                    <svg class="cal-periodo-ico" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/>
                        <line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                </button>

                <button type="button" class="cal-nav-btn" id="calendarioProximo" aria-label="Próximo mês">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                </button>
            </div>

            <!-- Visão padrão: grade de dias -->
            <div id="calendarioVistaDias">
                <div class="calendario-grade calendario-semana" aria-hidden="true">
                    <span>Dom</span><span>Seg</span><span>Ter</span><span>Qua</span><span>Qui</span><span>Sex</span><span>Sáb</span>
                </div>
                <div class="calendario-grade" id="calendarioDias" aria-label="Dias do mês"></div>
            </div>

            <!-- Visão rápida: seletor visual de Mês e Ano (sem <select> nativo) -->
            <div class="cal-seletor-rapido" id="calendarioSeletorRapido" hidden>
                <div class="cal-ano-bar">
                    <button type="button" class="cal-nav-btn cal-nav-sm" id="seletorAnoAnterior" aria-label="Ano anterior">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
                    </button>
                    <button type="button" class="cal-ano-titulo" id="seletorAlternarAnos" aria-label="Alternar entre meses e lista de anos">
                        <span id="seletorAnoTexto">2026</span>
                    </button>
                    <button type="button" class="cal-nav-btn cal-nav-sm" id="seletorAnoProximo" aria-label="Próximo ano">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                    </button>
                </div>
                <div class="cal-meses-grid" id="seletorMesesGrid"></div>
                <div class="cal-anos-grid" id="seletorAnosGrid" hidden></div>
            </div>

            <div class="calendario-status">
                <p id="calendarioDuracao" aria-live="polite"></p>
                <button type="button" class="calendario-hoje" id="calendarioHoje" hidden>Ir para hoje</button>
            </div>
        </div>

        <!-- Aviso inline quando o prazo excede 2 semanas (14 dias) -->
        <div class="calendario-aviso-longo-inline" id="calendarioAvisoLongoInline" role="status" hidden>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div>
                <strong id="calendarioAvisoLongoTitulo">Prazo acima de 2 semanas</strong>
                <p id="calendarioAvisoLongoDesc">Empréstimos longos pedem cuidado redobrado. Escolha apenas o tempo necessário.</p>
            </div>
        </div>

        <p class="calendario-legenda-ponto" id="calendarioLegendaHistorico" hidden>
            <span class="calendario-marca" aria-hidden="true"></span> Dias com pedidos anteriores (clique para ver)
        </p>

        <?php if ($historicoIndisponivel): ?>
            <p class="calendario-legenda">O histórico está indisponível neste momento.</p>
        <?php endif; ?>

        <section class="calendario-historico" id="calendarioDiaDetalhes" aria-label="Pedidos do dia" hidden>
            <div class="calendario-historico-conteudo">
                <h3 id="calendarioDiaTitulo"></h3>
                <ul id="calendarioDiaPedidos"></ul>
            </div>
        </section>
    </section>

    <!-- ══ ETAPA 3: RESUMO / NOTA FISCAL ══ -->
    <section class="pedido-etapa" id="etapaResumo" hidden>
        <article class="nota-fiscal" aria-label="Resumo do pedido em formato de comprovante">
            <header class="nf-header">
                <div>
                    <span class="nf-marca">C.I.R.C.U.I.T.O.</span>
                    <span class="nf-sub">Comprovante de solicitação</span>
                </div>
                <span class="nf-badge">Pré-envio</span>
            </header>

            <div class="nf-meta">
                <div><span>Solicitante</span><strong id="nfSolicitante">—</strong></div>
                <div><span>Emitido em</span><strong id="nfDataEmissao">—</strong></div>
            </div>

            <hr class="nf-div">

            <div class="nf-secao">
                <div class="nf-secao-topo">
                    <h3>Itens solicitados</h3>
                    <span class="nf-contagem" id="nfTotalItens">—</span>
                </div>
                <ul class="nf-itens" id="nfItensLista"></ul>
            </div>

            <hr class="nf-div">

            <div class="nf-secao">
                <div class="nf-secao-topo">
                    <h3>Período do empréstimo</h3>
                    <button type="button" class="nf-editar-link" id="nfEditarDatas">Alterar</button>
                </div>
                <div class="nf-datas-grid" id="nfDatasGrid">
                    <div class="nf-data-box">
                        <span>Retirada</span>
                        <strong id="nfRetirada">—</strong>
                    </div>
                    <div class="nf-data-box">
                        <span>Devolução</span>
                        <strong id="nfDevolucao">—</strong>
                    </div>
                </div>
                <div class="nf-duracao-row">
                    <span class="nf-duracao-pill" id="nfDuracao">—</span>
                    <span class="nf-alerta-pill" id="nfAlertaLongo" hidden>Acima de 2 semanas</span>
                </div>
            </div>

            <hr class="nf-div">

            <div class="nf-secao">
                <div class="nf-secao-topo">
                    <h3>Motivo informado</h3>
                    <button type="button" class="nf-editar-link" id="nfEditarMotivo">Alterar</button>
                </div>
                <p class="nf-motivo-texto" id="nfMotivoTexto">—</p>
            </div>

            <hr class="nf-div">

            <footer class="nf-rodape">
                O laboratório avalia o pedido antes de confirmar a retirada. Você receberá a decisão nas notificações.
            </footer>
        </article>
    </section>

    <p class="confirm-hint error" id="confirmHint" role="alert" hidden></p>

    <div class="confirm-actions">
        <?php if ($permitirTestePrazo): ?>
            <button type="button" class="calendario-teste" id="calendarioTeste" hidden>Simular atraso</button>
        <?php endif; ?>
        <button type="button" class="btn-confirm-cancel" id="fecharCalendario">Cancelar</button>
        <button type="button" class="btn-confirm-cancel" id="voltarEtapa" hidden>Voltar</button>
        <button type="button" class="btn-confirm-next" id="avancarEtapa">Escolher datas →</button>
        <button type="button" class="btn-confirm-submit" id="confirmarCalendario" hidden>Enviar pedido</button>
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
    [
        'hoje' => $hojeCalendario->format('Y-m-d'),
        'usuario' => (string) ($_SESSION['auth_user']['nome'] ?? 'Estudante'),
        'historico' => (object) $historicoCalendario,
    ],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
) ?></script>
<?php endif; ?>
