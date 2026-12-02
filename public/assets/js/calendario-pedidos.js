(() => {
    const el = id => document.getElementById(id);
    const calendario = el('confirmModal');
    if (!calendario) return;

    const { hoje, historico } = JSON.parse(el('calendarioPedidosDados').textContent);
    const aviso = el('avisoPrazoLongo');
    const avisoEnvio = el('avisoEnvioPedido');
    const chaveAviso = 'circuito.cart.ocultarAvisoEnvio';
    const dias = el('calendarioDias');
    const seletorMes = el('calendarioMes');
    const seletorAno = el('calendarioAno');
    const voltarHoje = el('calendarioHoje');
    const painelHistorico = el('calendarioDiaDetalhes');
    const retirada = el('escolherRetirada');
    const devolucao = el('escolherDevolucao');
    const testar = el('calendarioTeste');
    const enviar = el('confirmarCalendario');
    const motivoPedido = el('motivoPedido');
    const mensagemMotivo = 'Informe por que você deseja fazer este pedido.';
    const dataUTC = iso => new Date(iso + 'T00:00:00Z');
    const dataCurta = iso => iso.split('-').reverse().join('/');
    const dataPorExtenso = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'full', timeZone: 'UTC' });
    const diasEntre = (inicio, fim) => (dataUTC(fim) - dataUTC(inicio)) / 86400000;

    let ano;
    let mes;
    let inicio;
    let fim;
    let etapa;
    let somenteHistorico;
    let prazoAceito;
    let simulandoAtraso;
    let diaHistorico;
    let periodoHistorico;

    function mostrarErro(texto = '') {
        el('confirmHint').textContent = texto;
        el('confirmHint').hidden = texto === '';
    }
    motivoPedido.addEventListener('input', () => {
        if (motivoPedido.value.trim() && el('confirmHint').textContent === mensagemMotivo) mostrarErro();
    });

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

    function desenharDias(foco) {
        seletorMes.value = mes;
        const maisAnos = seletorAno.querySelector('[value="mais"]');
        if (maisAnos && !seletorAno.querySelector(`[value="${ano}"]`)) {
            const ultimoAno = Number(maisAnos.previousElementSibling.value);
            adicionarAnos(ultimoAno, ano);
        }
        seletorAno.value = ano;
        voltarHoje.hidden = seletorAno.value === hoje.slice(0, 4) && mes + 1 === Number(hoje.slice(5, 7));
        el('calendarioAnterior').disabled = ano === 2024 && mes === 0;
        el('calendarioProximo').disabled = ano === 9999 && mes === 11;
        const primeiroDia = new Date(Date.UTC(ano, mes, 1)).getUTCDay();
        const total = new Date(Date.UTC(ano, mes + 1, 0)).getUTCDate();
        const inicioMes = new Date(Date.UTC(ano, mes, 1)).toISOString().slice(0, 10);
        dias.replaceChildren();
        for (let i = 0; i < primeiroDia; i++) dias.append(document.createElement('span'));

        for (let dia = 1; dia <= total; dia++) {
            const iso = new Date(Date.UTC(ano, mes, dia)).toISOString().slice(0, 10);
            const pedidos = Object.values(historico[iso] ?? {});
            const podeEscolher = !somenteHistorico && iso >= hoje && (etapa !== 'fim' || iso > inicio);
            const botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'calendario-dia';
            botao.dataset.data = iso;
            botao.textContent = dia;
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
                    if (dia === total && !(ano === 9999 && mes === 11)) {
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
    }

    function maxData(a, b) {
        return a > b ? a : b;
    }

    function atualizar(foco) {
        retirada.setAttribute('aria-pressed', String(etapa === 'inicio'));
        devolucao.setAttribute('aria-pressed', String(etapa === 'fim'));
        devolucao.disabled = !inicio;
        el('dataRetiradaEscolhida').textContent = inicio ? dataCurta(inicio) : 'Escolher dia';
        el('dataDevolucaoEscolhida').textContent = fim ? dataCurta(fim) : 'Escolher dia';
        const duracao = fim ? diasEntre(inicio, fim) : 0;
        el('calendarioDuracao').textContent = somenteHistorico ? '' : simulandoAtraso ? 'Simulação de atraso selecionada.'
            : fim ? (duracao === 1 ? '1 dia de empréstimo' : duracao + ' dias de empréstimo')
                : inicio ? 'Agora escolha a devolução.' : 'Escolha o dia da retirada.';
        el('calendarioMotivo').hidden = somenteHistorico;
        if (testar) testar.setAttribute('aria-pressed', String(simulandoAtraso));
        enviar.disabled = !fim && !simulandoAtraso;
        mostrarErro();
        desenharDias(foco);
    }

    function irPara(data) {
        ano = Number(data.slice(0, 4));
        mes = Number(data.slice(5, 7)) - 1;
        desenharDias();
    }

    function mudarMes(delta) {
        const novoMes = new Date(Date.UTC(ano, mes + delta, 1));
        ano = novoMes.getUTCFullYear();
        mes = novoMes.getUTCMonth();
        if (!somenteHistorico) fecharHistorico();
        desenharDias();
    }

    function abrir(modoHistorico) {
        if (!modoHistorico && coletarPayloadCarrinho().length === 0) return;
        somenteHistorico = modoHistorico;
        inicio = '';
        fim = '';
        etapa = 'inicio';
        prazoAceito = false;
        simulandoAtraso = false;
        motivoPedido.value = '';
        el('calendarioSelecao').hidden = modoHistorico;
        fecharHistorico();
        el('confirmTitulo').textContent = modoHistorico ? 'Histórico no calendário' : 'Datas do empréstimo';
        el('calendarioInstrucao').textContent = modoHistorico ? 'Consulte os pedidos que você fez desde 2024.'
            : 'Escolha a retirada e a devolução. O laboratório avalia o pedido antes de confirmar.';
        el('fecharCalendario').textContent = modoHistorico ? 'Fechar' : 'Cancelar';
        enviar.hidden = modoHistorico;
        if (testar) testar.hidden = modoHistorico;
        irPara(hoje);
        atualizar();
        calendario.showModal();
        seletorMes.focus();
    }

    el('btnEnviar')?.addEventListener('click', () => abrir(false));
    el('abrirHistoricoCalendario').addEventListener('click', () => abrir(true));
    el('fecharCalendario').addEventListener('click', () => calendario.close());
    el('calendarioAnterior').addEventListener('click', () => mudarMes(-1));
    el('calendarioProximo').addEventListener('click', () => mudarMes(1));
    voltarHoje.addEventListener('click', () => {
        fecharHistorico();
        irPara(hoje);
        seletorMes.focus();
    });
    seletorMes.addEventListener('change', () => mudarMes(Number(seletorMes.value) - mes));
    function adicionarAnos(ultimoAno, novoLimite) {
        const maisAnos = seletorAno.querySelector('[value="mais"]');
        for (let novoAno = ultimoAno + 1; novoAno <= Math.min(novoLimite, 9999); novoAno++) {
            maisAnos.before(new Option(novoAno, novoAno));
        }
        if (novoLimite >= 9999) maisAnos.remove();
    }
    seletorAno.addEventListener('change', () => {
        if (seletorAno.value === 'mais') {
            const ultimoAno = Number(seletorAno.selectedOptions[0].previousElementSibling.value);
            adicionarAnos(ultimoAno, ultimoAno + 5);
            ano = ultimoAno + 1;
        } else {
            ano = Number(seletorAno.value);
        }
        if (!somenteHistorico) fecharHistorico();
        desenharDias();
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
        motivoPedido.focus();
    });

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
