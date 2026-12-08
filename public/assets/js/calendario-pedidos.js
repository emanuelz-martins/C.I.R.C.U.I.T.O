(() => {
    const el = id => document.getElementById(id);
    const calendario = el('confirmModal');
    if (!calendario) return;

    const dadosIniciais = JSON.parse(el('calendarioPedidosDados').textContent);
    const { hoje, historico } = dadosIniciais;
    const nomeUsuario = (dadosIniciais.usuario || 'Estudante').trim();

    const aviso = el('avisoPrazoLongo');
    const avisoEnvio = el('avisoEnvioPedido');
    const chaveAviso = 'circuito.cart.ocultarAvisoEnvio';

    const stepper = el('pedidoStepper');
    const stepperBotoes = Array.from(stepper.querySelectorAll('.stepper-item'));
    const stepperLinhas = Array.from(stepper.querySelectorAll('.stepper-linha'));

    const secMotivo = el('etapaMotivo');
    const secDatas = el('etapaDatas');
    const secResumo = el('etapaResumo');

    const dias = el('calendarioDias');
    const vistaDias = el('calendarioVistaDias');
    const seletorRapido = el('calendarioSeletorRapido');
    const periodoBtn = el('calendarioPeriodoBtn');
    const periodoTexto = el('calendarioPeriodoTexto');
    const seletorAnoTexto = el('seletorAnoTexto');
    const seletorMesesGrid = el('seletorMesesGrid');
    const seletorAnosGrid = el('seletorAnosGrid');
    const voltarHoje = el('calendarioHoje');
    const painelHistorico = el('calendarioDiaDetalhes');
    const legendaHistorico = el('calendarioLegendaHistorico');
    const avisoLongoInline = el('calendarioAvisoLongoInline');

    const retirada = el('escolherRetirada');
    const devolucao = el('escolherDevolucao');
    const testar = el('calendarioTeste');
    const fecharBtn = el('fecharCalendario');
    const voltarBtn = el('voltarEtapa');
    const avancarBtn = el('avancarEtapa');
    const enviar = el('confirmarCalendario');
    const motivoPedido = el('motivoPedido');
    const motivoContador = el('motivoContador');

    const mesesCompletos = [
        'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
        'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
    ];
    const mesesCurtos = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    const diasSemanaCurto = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
    const diasSemanaLongo = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

    const mensagemMotivo = 'Informe por que você deseja fazer este pedido.';
    const dataUTC = iso => new Date(iso + 'T00:00:00Z');
    const dataCurta = iso => iso.split('-').reverse().join('/');
    const dataPorExtenso = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'full', timeZone: 'UTC' });
    const diasEntre = (a, b) => (dataUTC(b) - dataUTC(a)) / 86400000;
    const diaSemanaCurto = iso => diasSemanaCurto[dataUTC(iso).getUTCDay()];
    const diaSemanaLongo = iso => diasSemanaLongo[dataUTC(iso).getUTCDay()];
    const dataComSemana = iso => diaSemanaCurto(iso) + ', ' + dataCurta(iso);
    const maxData = (a, b) => (a > b ? a : b);

    const anoMin = 2024;
    const anoMax = 9999;

    let ano;
    let mes;
    let inicio;
    let fim;
    let etapa; // 'inicio' | 'fim'
    let passoAtual = 1; // 1 = Motivo, 2 = Datas, 3 = Resumo
    let somenteHistorico = false;
    let prazoAceito = false;
    let simulandoAtraso = false;
    let diaHistorico = '';
    let periodoHistorico = null;
    let seletorAberto = false;
    let seletorModo = 'meses'; // 'meses' | 'anos'
    let seletorAnoVisivel = 2026;
    let seletorDecadaInicio = 2024;

    function mostrarErro(texto = '') {
        el('confirmHint').textContent = texto;
        el('confirmHint').hidden = texto === '';
    }

    function coletarItensResumo() {
        const lista = document.getElementById('cartList');
        if (!lista) return [];
        const itens = [];
        lista.querySelectorAll('.cart-item').forEach(itemEl => {
            const id = parseInt(itemEl.id.replace('item-', ''), 10);
            if (!Number.isInteger(id) || id <= 0) return;
            const qtyInput = document.getElementById('qty-' + id);
            const quantidade = Math.max(1, parseInt(qtyInput ? qtyInput.value : '1', 10) || 1);
            const nome = itemEl.querySelector('.item-nome')?.textContent?.trim() || ('Item #' + id);
            const categoria = itemEl.querySelector('.item-categoria')?.textContent?.trim() || '';
            itens.push({ id, nome, categoria, quantidade });
        });
        return itens;
    }

    function atualizarResumoChipMotivo() {
        const itens = coletarItensResumo();
        const totalUnidades = itens.reduce((acc, it) => acc + it.quantidade, 0);
        const rotuloItens = itens.length === 1 ? '1 item' : itens.length + ' itens';
        const rotuloUn = totalUnidades === 1 ? '1 unidade' : totalUnidades + ' unidades';
        el('motivoResumoTexto').textContent = rotuloItens + ' no pedido · ' + rotuloUn;
    }

    function atualizarContadorMotivo() {
        if (motivoContador) motivoContador.textContent = motivoPedido.value.length + '/1500';
    }

    motivoPedido.addEventListener('input', () => {
        atualizarContadorMotivo();
        if (motivoPedido.value.trim() && el('confirmHint').textContent === mensagemMotivo) mostrarErro();
        atualizarStepper();
    });

    motivoPedido.addEventListener('keydown', evento => {
        if ((evento.ctrlKey || evento.metaKey) && evento.key === 'Enter' && passoAtual === 1) {
            evento.preventDefault();
            irParaPasso(2);
        }
    });

    /* ── Seletor visual rápido de Mês e Ano ──────────────── */
    function fecharSeletorRapido() {
        seletorAberto = false;
        seletorModo = 'meses';
        seletorRapido.hidden = true;
        vistaDias.hidden = false;
        periodoBtn.setAttribute('aria-expanded', 'false');
    }

    function abrirSeletorRapido() {
        seletorAberto = true;
        seletorModo = 'meses';
        seletorAnoVisivel = ano;
        seletorDecadaInicio = Math.max(anoMin, Math.floor((ano - anoMin) / 12) * 12 + anoMin);
        vistaDias.hidden = true;
        seletorRapido.hidden = false;
        periodoBtn.setAttribute('aria-expanded', 'true');
        renderizarSeletorRapido();
    }

    function renderizarSeletorRapido() {
        const hojeAno = Number(hoje.slice(0, 4));
        const hojeMes = Number(hoje.slice(5, 7)) - 1;

        if (seletorModo === 'meses') {
            seletorAnoTexto.textContent = String(seletorAnoVisivel);
            el('seletorAlternarAnos').setAttribute('aria-label', 'Escolher outro ano (atual: ' + seletorAnoVisivel + ')');
            el('seletorAnoAnterior').disabled = seletorAnoVisivel <= anoMin;
            el('seletorAnoProximo').disabled = seletorAnoVisivel >= anoMax;
            seletorMesesGrid.hidden = false;
            seletorAnosGrid.hidden = true;
            seletorMesesGrid.replaceChildren();

            mesesCurtos.forEach((sigla, idx) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'cal-mes-opcao';
                btn.textContent = sigla;
                btn.setAttribute('aria-label', mesesCompletos[idx] + ' de ' + seletorAnoVisivel);
                btn.setAttribute('aria-pressed', String(seletorAnoVisivel === ano && idx === mes));
                if (seletorAnoVisivel === hojeAno && idx === hojeMes) btn.classList.add('atual');
                btn.addEventListener('click', () => {
                    ano = seletorAnoVisivel;
                    mes = idx;
                    if (!somenteHistorico) fecharHistorico();
                    fecharSeletorRapido();
                    desenharDias();
                    periodoBtn.focus();
                });
                seletorMesesGrid.append(btn);
            });
        } else {
            const fimBloco = Math.min(anoMax, seletorDecadaInicio + 11);
            seletorAnoTexto.textContent = seletorDecadaInicio + ' – ' + fimBloco;
            el('seletorAlternarAnos').setAttribute('aria-label', 'Voltar para meses de ' + seletorAnoVisivel);
            el('seletorAnoAnterior').disabled = seletorDecadaInicio <= anoMin;
            el('seletorAnoProximo').disabled = fimBloco >= anoMax;
            seletorMesesGrid.hidden = true;
            seletorAnosGrid.hidden = false;
            seletorAnosGrid.replaceChildren();

            for (let y = seletorDecadaInicio; y <= fimBloco; y++) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'cal-ano-opcao';
                btn.textContent = String(y);
                btn.setAttribute('aria-pressed', String(y === ano));
                if (y === hojeAno) btn.classList.add('atual');
                btn.addEventListener('click', () => {
                    seletorAnoVisivel = y;
                    seletorModo = 'meses';
                    renderizarSeletorRapido();
                });
                seletorAnosGrid.append(btn);
            }
        }
    }

    periodoBtn.addEventListener('click', () => {
        if (seletorAberto) fecharSeletorRapido();
        else abrirSeletorRapido();
    });

    el('seletorAlternarAnos').addEventListener('click', () => {
        if (seletorModo === 'meses') {
            seletorDecadaInicio = Math.max(anoMin, Math.floor((seletorAnoVisivel - anoMin) / 12) * 12 + anoMin);
            seletorModo = 'anos';
        } else {
            seletorModo = 'meses';
        }
        renderizarSeletorRapido();
    });

    el('seletorAnoAnterior').addEventListener('click', () => {
        if (seletorModo === 'meses') {
            seletorAnoVisivel = Math.max(anoMin, seletorAnoVisivel - 1);
        } else {
            seletorDecadaInicio = Math.max(anoMin, seletorDecadaInicio - 12);
        }
        renderizarSeletorRapido();
    });

    el('seletorAnoProximo').addEventListener('click', () => {
        if (seletorModo === 'meses') {
            seletorAnoVisivel = Math.min(anoMax, seletorAnoVisivel + 1);
        } else {
            seletorDecadaInicio = Math.min(anoMax - 11, seletorDecadaInicio + 12);
        }
        renderizarSeletorRapido();
    });

    /* ── Histórico do dia no calendário ──────────────────── */
    function fecharHistorico() {
        diaHistorico = '';
        periodoHistorico = null;
        painelHistorico.hidden = true;
    }

    function verPedidosDoDia(iso, idAtivo) {
        const pedidos = Object.entries(historico[iso] ?? {}).reverse();
        if (!pedidos.length) {
            fecharHistorico();
            return;
        }
        const abrirPainel = painelHistorico.hidden;
        diaHistorico = iso;
        idAtivo ??= pedidos[0][0];
        const lista = el('calendarioDiaPedidos');
        lista.replaceChildren();
        painelHistorico.hidden = false;
        painelHistorico.classList.toggle('abrindo', abrirPainel);
        el('calendarioDiaTitulo').textContent = 'Pedidos de ' + dataCurta(iso);
        for (const [id, pedido] of pedidos) {
            const temPeriodo = pedido.retirada && pedido.devolucao && pedido.retirada <= pedido.devolucao;
            const ativo = somenteHistorico && id === idAtivo;
            if (ativo) {
                periodoHistorico = temPeriodo ? [pedido.retirada, pedido.devolucao] : [iso, iso];
            }
            const linha = document.createElement('li');
            linha.classList.toggle('ativo', ativo);
            const link = document.createElement('a');
            link.href = './pedido.php?id=' + encodeURIComponent(id);
            link.textContent = 'Pedido #' + id;
            const itens = document.createElement('p');
            itens.textContent = pedido.itens.join(', ') || 'Itens indisponíveis';
            linha.append(link, itens);
            if (temPeriodo) {
                const periodo = document.createElement('p');
                periodo.className = 'calendario-historico-prazo';
                periodo.textContent = dataCurta(pedido.retirada) + ' a ' + dataCurta(pedido.devolucao);
                linha.append(periodo);
            }
            if (somenteHistorico && pedidos.length > 1) {
                const destacar = document.createElement('button');
                destacar.type = 'button';
                destacar.textContent = 'Destacar período';
                destacar.setAttribute('aria-pressed', String(ativo));
                destacar.setAttribute('aria-label', 'Destacar período do pedido ' + id);
                destacar.addEventListener('click', () => {
                    verPedidosDoDia(iso, id);
                    desenharDias();
                    lista.querySelector('button[aria-pressed="true"]')?.focus();
                });
                linha.append(destacar);
            }
            lista.append(linha);
        }
    }

    /* ── Prévia do intervalo no hover (ao escolher devolução) */
    function limparPreviaIntervalo() {
        dias.querySelectorAll('.intervalo-previa').forEach(b => b.classList.remove('intervalo-previa'));
    }

    function aplicarPreviaIntervalo(isoAlvo) {
        limparPreviaIntervalo();
        if (somenteHistorico || etapa !== 'fim' || !inicio || fim || !isoAlvo || isoAlvo <= inicio) return;
        dias.querySelectorAll('.calendario-dia').forEach(btn => {
            const d = btn.dataset.data;
            if (d > inicio && d <= isoAlvo) btn.classList.add('intervalo-previa');
        });
    }

    dias.addEventListener('mouseleave', limparPreviaIntervalo);

    /* ── Desenho da grade de dias ────────────────────────── */
    function desenharDias(foco) {
        periodoTexto.textContent = mesesCompletos[mes] + ' ' + ano;
        voltarHoje.hidden = ano === Number(hoje.slice(0, 4)) && mes + 1 === Number(hoje.slice(5, 7));
        el('calendarioAnterior').disabled = ano === anoMin && mes === 0;
        el('calendarioProximo').disabled = ano === anoMax && mes === 11;

        const primeiroDia = new Date(Date.UTC(ano, mes, 1)).getUTCDay();
        const total = new Date(Date.UTC(ano, mes + 1, 0)).getUTCDate();
        const inicioMes = new Date(Date.UTC(ano, mes, 1)).toISOString().slice(0, 10);
        let mesTemHistorico = false;

        dias.replaceChildren();
        for (let i = 0; i < primeiroDia; i++) dias.append(document.createElement('span'));

        for (let dia = 1; dia <= total; dia++) {
            const iso = new Date(Date.UTC(ano, mes, dia)).toISOString().slice(0, 10);
            const pedidos = Object.values(historico[iso] ?? {});
            if (pedidos.length) mesTemHistorico = true;

            const podeEscolher = !somenteHistorico && iso >= hoje && (etapa !== 'fim' || iso > inicio);
            const botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'calendario-dia';
            botao.dataset.data = iso;
            botao.textContent = String(dia);
            botao.disabled = !podeEscolher && pedidos.length === 0;

            const selecionado = iso === inicio || iso === fim;
            if (!somenteHistorico) botao.setAttribute('aria-pressed', String(selecionado));
            else if (pedidos.length) botao.setAttribute('aria-pressed', String(iso === diaHistorico));

            if (iso === hoje) {
                botao.classList.add('hoje');
                botao.setAttribute('aria-current', 'date');
            }
            if (inicio && fim && iso > inicio && iso < fim) botao.classList.add('intervalo');

            let rotulo = dataPorExtenso.format(dataUTC(iso));
            if (somenteHistorico && periodoHistorico && iso >= periodoHistorico[0] && iso <= periodoHistorico[1]) {
                botao.classList.add('historico-intervalo');
                const diasVisiveis = diasEntre(maxData(inicioMes, periodoHistorico[0]), iso);
                botao.style.setProperty('--espera-periodo', Math.min(300, diasVisiveis * 22) + 'ms');
                rotulo += '. Período do pedido selecionado';
            }
            if (pedidos.length) {
                const nomes = pedidos.flatMap(pedido => pedido.itens).join(', ') || 'Ver pedidos';
                botao.title = nomes;
                rotulo += '. Histórico: ' + nomes;
                const marca = document.createElement('span');
                marca.className = 'calendario-marca';
                marca.setAttribute('aria-hidden', 'true');
                botao.append(marca);
            }
            botao.setAttribute('aria-label', rotulo);

            if (podeEscolher && etapa === 'fim' && !fim) {
                botao.addEventListener('mouseenter', () => aplicarPreviaIntervalo(iso));
                botao.addEventListener('focus', () => aplicarPreviaIntervalo(iso));
            }

            botao.addEventListener('click', () => {
                if (somenteHistorico && iso === diaHistorico) fecharHistorico();
                else verPedidosDoDia(iso);
                if (somenteHistorico) {
                    desenharDias(iso);
                    return;
                }
                if (!podeEscolher) return;
                simulandoAtraso = false;
                prazoAceito = false;
                if (etapa === 'inicio') {
                    inicio = iso;
                    fim = '';
                    etapa = 'fim';
                    if (dia === total && !(ano === anoMax && mes === 11)) {
                        mudarMes(1);
                        atualizar(dias.querySelector('button:not(:disabled)')?.dataset.data);
                        return;
                    }
                } else {
                    fim = iso;
                }
                atualizar(etapa === 'fim' && !fim && iso === inicio
                    ? new Date(dataUTC(iso).getTime() + 86400000).toISOString().slice(0, 10) : iso);
                if (fim && diasEntre(inicio, fim) > 14) aviso.showModal();
            });

            dias.append(botao);
            if (iso === foco && !botao.disabled) botao.focus();
        }

        if (legendaHistorico) legendaHistorico.hidden = !mesTemHistorico;
    }

    /* ── Atualização de estado da etapa de datas ─────────── */
    function atualizar(foco) {
        retirada.setAttribute('aria-pressed', String(etapa === 'inicio'));
        devolucao.setAttribute('aria-pressed', String(etapa === 'fim'));
        devolucao.disabled = !inicio;

        el('dataRetiradaEscolhida').textContent = inicio ? dataCurta(inicio) : 'Escolher dia';
        el('dataRetiradaSemana').textContent = inicio ? diaSemanaLongo(inicio) : 'Selecione no calendário';
        el('dataDevolucaoEscolhida').textContent = fim ? dataCurta(fim) : 'Escolher dia';
        el('dataDevolucaoSemana').textContent = fim
            ? diaSemanaLongo(fim)
            : (inicio ? 'Escolha quando devolver' : 'Após a retirada');

        const duracao = fim ? diasEntre(inicio, fim) : 0;
        el('calendarioDuracao').textContent = somenteHistorico ? '' : simulandoAtraso
            ? 'Simulação de atraso selecionada.'
            : fim
                ? (duracao === 1 ? '1 dia de empréstimo' : duracao + ' dias de empréstimo')
                : inicio ? 'Agora escolha o dia da devolução.' : 'Escolha o dia da retirada.';

        const prazoLongo = !somenteHistorico && !simulandoAtraso && duracao > 14;
        if (avisoLongoInline) {
            avisoLongoInline.hidden = !prazoLongo;
            if (prazoLongo) {
                el('calendarioAvisoLongoTitulo').textContent = prazoAceito
                    ? 'Prazo acima de 2 semanas (' + duracao + ' dias) · Confirmado'
                    : 'Prazo acima de 2 semanas (' + duracao + ' dias)';
                el('calendarioAvisoLongoDesc').textContent = prazoAceito
                    ? 'Você optou por manter este prazo. O laboratório avaliará a necessidade.'
                    : 'Empréstimos longos pedem cuidado redobrado. Escolha apenas o tempo necessário.';
            }
        }

        if (testar) testar.setAttribute('aria-pressed', String(simulandoAtraso));
        mostrarErro();
        atualizarBotoesRodape();
        atualizarStepper();
        desenharDias(foco);
    }

    function irPara(data) {
        ano = Number(data.slice(0, 4));
        mes = Number(data.slice(5, 7)) - 1;
        fecharSeletorRapido();
        desenharDias();
    }

    function mudarMes(delta) {
        const novoMes = new Date(Date.UTC(ano, mes + delta, 1));
        const novoAno = novoMes.getUTCFullYear();
        if (novoAno < anoMin || novoAno > anoMax) return;
        ano = novoAno;
        mes = novoMes.getUTCMonth();
        if (!somenteHistorico) fecharHistorico();
        if (seletorAberto) fecharSeletorRapido();
        desenharDias();
    }

    /* ── Etapa 3: Nota Fiscal / Resumo do pedido ─────────── */
    function preencherNotaFiscal() {
        const itens = coletarItensResumo();
        const totalUnidades = itens.reduce((acc, it) => acc + it.quantidade, 0);

        el('nfSolicitante').textContent = nomeUsuario;
        el('nfDataEmissao').textContent = dataCurta(hoje);
        el('nfTotalItens').textContent = (itens.length === 1 ? '1 item' : itens.length + ' itens')
            + ' · ' + (totalUnidades === 1 ? '1 un.' : totalUnidades + ' un.');

        const lista = el('nfItensLista');
        lista.replaceChildren();
        itens.forEach(item => {
            const li = document.createElement('li');
            const esq = document.createElement('div');
            esq.className = 'nf-item-nome';
            esq.textContent = item.nome;
            if (item.categoria) {
                const cat = document.createElement('span');
                cat.className = 'nf-item-cat';
                cat.textContent = item.categoria;
                esq.append(cat);
            }
            const qtd = document.createElement('span');
            qtd.className = 'nf-item-qtd';
            qtd.textContent = item.quantidade + '×';
            li.append(esq, qtd);
            lista.append(li);
        });

        const datasGrid = el('nfDatasGrid');
        const alertaLongo = el('nfAlertaLongo');
        if (simulandoAtraso) {
            datasGrid.hidden = true;
            el('nfDuracao').textContent = 'Simulação de atraso (ambiente local)';
            alertaLongo.hidden = true;
        } else {
            datasGrid.hidden = false;
            el('nfRetirada').textContent = inicio ? dataComSemana(inicio) : '—';
            el('nfDevolucao').textContent = fim ? dataComSemana(fim) : '—';
            const duracao = fim ? diasEntre(inicio, fim) : 0;
            el('nfDuracao').textContent = duracao === 1 ? '1 dia de empréstimo' : duracao + ' dias de empréstimo';
            alertaLongo.hidden = duracao <= 14;
        }

        el('nfMotivoTexto').textContent = motivoPedido.value.trim();
    }

    /* ── Controle de etapas (1 → 2 → 3) ──────────────────── */
    function datasProntas() {
        return simulandoAtraso || (Boolean(inicio) && Boolean(fim));
    }

    function atualizarStepper() {
        if (somenteHistorico) return;
        const motivoOk = motivoPedido.value.trim() !== '';
        const datasOk = datasProntas();

        stepperBotoes.forEach(btn => {
            const p = Number(btn.dataset.passo);
            const ativo = p === passoAtual;
            const concluido = p < passoAtual;
            btn.classList.toggle('ativo', ativo);
            btn.classList.toggle('concluido', concluido);
            const numEl = btn.querySelector('.stepper-num');
            if (numEl) numEl.textContent = concluido ? '✓' : String(p);
            if (ativo) btn.setAttribute('aria-current', 'step');
            else btn.removeAttribute('aria-current');

            if (p === 1) btn.disabled = false;
            else if (p === 2) btn.disabled = !motivoOk;
            else if (p === 3) btn.disabled = !motivoOk || !datasOk;
        });

        stepperLinhas.forEach((linha, idx) => {
            linha.classList.toggle('ativa', passoAtual > idx + 1);
        });
    }

    function atualizarBotoesRodape() {
        if (somenteHistorico) {
            fecharBtn.hidden = false;
            fecharBtn.textContent = 'Fechar';
            voltarBtn.hidden = true;
            avancarBtn.hidden = true;
            enviar.hidden = true;
            if (testar) testar.hidden = true;
            return;
        }

        if (passoAtual === 1) {
            fecharBtn.hidden = false;
            fecharBtn.textContent = 'Cancelar';
            voltarBtn.hidden = true;
            avancarBtn.hidden = false;
            avancarBtn.textContent = 'Escolher datas →';
            avancarBtn.disabled = false;
            enviar.hidden = true;
            if (testar) testar.hidden = true;
        } else if (passoAtual === 2) {
            fecharBtn.hidden = true;
            voltarBtn.hidden = false;
            voltarBtn.textContent = '← Voltar';
            avancarBtn.hidden = false;
            avancarBtn.textContent = 'Ver resumo →';
            avancarBtn.disabled = !datasProntas();
            enviar.hidden = true;
            if (testar) testar.hidden = false;
        } else {
            fecharBtn.hidden = true;
            voltarBtn.hidden = false;
            voltarBtn.textContent = '← Voltar';
            avancarBtn.hidden = true;
            enviar.hidden = false;
            enviar.disabled = !datasProntas();
            if (testar) testar.hidden = true;
        }
    }

    function irParaPasso(destino) {
        mostrarErro();
        if (destino >= 2 && motivoPedido.value.trim() === '') {
            passoAtual = 1;
            renderizarPasso();
            mostrarErro(mensagemMotivo);
            motivoPedido.focus();
            return;
        }
        if (destino === 3) {
            if (!datasProntas()) {
                mostrarErro('Escolha a data de retirada e a de devolução.');
                return;
            }
            const duracao = fim ? diasEntre(inicio, fim) : 0;
            if (!simulandoAtraso && duracao > 14 && !prazoAceito) {
                aviso.showModal();
                return;
            }
            preencherNotaFiscal();
        }
        passoAtual = destino;
        renderizarPasso();
    }

    function renderizarPasso() {
        secMotivo.hidden = somenteHistorico || passoAtual !== 1;
        secDatas.hidden = !somenteHistorico && passoAtual !== 2;
        secResumo.hidden = somenteHistorico || passoAtual !== 3;
        stepper.hidden = somenteHistorico;

        if (somenteHistorico) {
            el('confirmTitulo').textContent = 'Histórico no calendário';
            el('calendarioInstrucao').textContent = 'Consulte os pedidos que você fez desde 2024.';
        } else if (passoAtual === 1) {
            el('confirmTitulo').textContent = 'Motivo do pedido';
            el('calendarioInstrucao').textContent = 'Explique brevemente como você pretende usar os materiais solicitados.';
            atualizarResumoChipMotivo();
        } else if (passoAtual === 2) {
            el('confirmTitulo').textContent = 'Datas do empréstimo';
            el('calendarioInstrucao').textContent = 'Escolha a retirada e a devolução. O laboratório avalia o pedido antes de confirmar.';
            fecharSeletorRapido();
            atualizar();
        } else {
            el('confirmTitulo').textContent = 'Resumo do pedido';
            el('calendarioInstrucao').textContent = 'Confira as informações abaixo antes de enviar ao laboratório.';
        }

        atualizarBotoesRodape();
        atualizarStepper();
        calendario.scrollTop = 0;

        if (!somenteHistorico) {
            if (passoAtual === 1) setTimeout(() => motivoPedido.focus(), 40);
            else if (passoAtual === 2) setTimeout(() => periodoBtn.focus(), 40);
            else setTimeout(() => enviar.focus(), 40);
        }
    }

    function abrir(modoHistorico) {
        if (!modoHistorico && coletarPayloadCarrinho().length === 0) return;
        somenteHistorico = modoHistorico;
        inicio = '';
        fim = '';
        etapa = 'inicio';
        passoAtual = modoHistorico ? 2 : 1;
        prazoAceito = false;
        simulandoAtraso = false;
        motivoPedido.value = '';
        atualizarContadorMotivo();
        el('calendarioSelecao').hidden = modoHistorico;
        fecharHistorico();
        fecharSeletorRapido();
        irPara(hoje);
        atualizar();
        renderizarPasso();
        calendario.showModal();
        if (modoHistorico) periodoBtn.focus();
    }

    /* ── Eventos gerais ──────────────────────────────────── */
    el('btnEnviar')?.addEventListener('click', () => abrir(false));
    el('abrirHistoricoCalendario').addEventListener('click', () => abrir(true));
    fecharBtn.addEventListener('click', () => calendario.close());
    el('fecharModalX').addEventListener('click', () => calendario.close());
    calendario.addEventListener('click', evento => {
        if (evento.target !== calendario) return;
        const r = calendario.getBoundingClientRect();
        const fora = evento.clientX < r.left || evento.clientX > r.right || evento.clientY < r.top || evento.clientY > r.bottom;
        if (fora) calendario.close();
    });

    voltarBtn.addEventListener('click', () => {
        if (passoAtual > 1) irParaPasso(passoAtual - 1);
    });
    avancarBtn.addEventListener('click', () => {
        if (passoAtual === 1) irParaPasso(2);
        else if (passoAtual === 2) irParaPasso(3);
    });

    stepperBotoes.forEach(btn => {
        btn.addEventListener('click', () => {
            const p = Number(btn.dataset.passo);
            if (p !== passoAtual) irParaPasso(p);
        });
    });

    el('nfEditarMotivo').addEventListener('click', () => irParaPasso(1));
    el('nfEditarDatas').addEventListener('click', () => irParaPasso(2));

    el('calendarioAnterior').addEventListener('click', () => mudarMes(-1));
    el('calendarioProximo').addEventListener('click', () => mudarMes(1));
    voltarHoje.addEventListener('click', () => {
        fecharHistorico();
        irPara(hoje);
        periodoBtn.focus();
    });

    retirada.addEventListener('click', () => {
        etapa = 'inicio';
        irPara(inicio || hoje);
        atualizar();
    });
    devolucao.addEventListener('click', () => {
        etapa = 'fim';
        irPara(fim || inicio);
        atualizar();
    });
    testar?.addEventListener('click', () => {
        simulandoAtraso = !simulandoAtraso;
        inicio = '';
        fim = '';
        etapa = 'inicio';
        atualizar();
    });

    /* ── Aviso de prazo acima de 2 semanas ───────────────── */
    function reverPrazo() {
        aviso.close();
        const dataAnterior = fim;
        fim = '';
        atualizar(dataAnterior);
    }
    el('reverPrazo').addEventListener('click', reverPrazo);
    aviso.addEventListener('cancel', evento => {
        evento.preventDefault();
        reverPrazo();
    });
    el('aceitarPrazo').addEventListener('click', () => {
        prazoAceito = true;
        aviso.close();
        atualizar();
        avancarBtn.focus();
    });

    /* ── Preparação e envio final ────────────────────────── */
    function prepararEnvio() {
        const payload = coletarPayloadCarrinho();
        if (!payload.length) {
            mostrarErro('Seu carrinho está vazio.');
            return false;
        }
        if (!simulandoAtraso && (!inicio || !fim)) return false;
        const duracao = fim ? diasEntre(inicio, fim) : 0;
        if (duracao > 14 && !prazoAceito) {
            aviso.showModal();
            return false;
        }
        const motivo = motivoPedido.value.trim();
        if (!motivo) {
            irParaPasso(1);
            mostrarErro(mensagemMotivo);
            motivoPedido.focus();
            return false;
        }
        el('cartPayloadInput').value = JSON.stringify(payload);
        el('prazoDevolucaoInput').value = simulandoAtraso ? 'teste' : 'calendario';
        el('prazoRetiradaInput').value = inicio;
        el('prazoDataInput').value = fim;
        el('motivoPedidoInput').value = motivo;
        el('prazoLongoInput').value = prazoAceito ? '1' : '';
        return true;
    }

    function submeterPedido() {
        enviar.disabled = true;
        el('formEnviarPedido').requestSubmit();
    }

    enviar.addEventListener('click', () => {
        if (!prepararEnvio()) return;
        let ocultar = false;
        try { ocultar = localStorage.getItem(chaveAviso) === '1'; } catch { /* Navegador sem armazenamento. */ }
        if (ocultar) {
            submeterPedido();
            return;
        }
        el('ocultarAvisoEnvio').checked = false;
        avisoEnvio.showModal();
    });
    el('reverEnvio').addEventListener('click', () => avisoEnvio.close());
    el('enviarAposAviso').addEventListener('click', () => {
        avisoEnvio.close();
        if (!prepararEnvio()) return;
        if (el('ocultarAvisoEnvio').checked) {
            try { localStorage.setItem(chaveAviso, '1'); } catch { /* Navegador sem armazenamento. */ }
        }
        submeterPedido();
    });
})();
