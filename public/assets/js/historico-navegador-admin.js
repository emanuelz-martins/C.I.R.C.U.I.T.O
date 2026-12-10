(function () {
    'use strict';

    var cfgEl = document.getElementById('adminPreviewConfig');
    if (!cfgEl) return;

    var cfg = {};
    try {
        cfg = JSON.parse(cfgEl.textContent || '{}');
    } catch (e) {
        return;
    }

    var adminId = Number(cfg.adminId || 0);
    if (!adminId) return;

    var STORAGE_KEY = 'circuito_admin_nav_historico_' + adminId;
    var LIMITE_ITENS = 100;
    var VALIDADE_MS = 30 * 24 * 60 * 60 * 1000;

    function pad2(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function formatarAgora(date) {
        var d = date || new Date();
        return (
            pad2(d.getDate()) + '/' +
            pad2(d.getMonth() + 1) + '/' +
            d.getFullYear() + ' às ' +
            pad2(d.getHours()) + ':' +
            pad2(d.getMinutes())
        );
    }

    function listar() {
        try {
            var bruto = window.localStorage.getItem(STORAGE_KEY);
            if (!bruto) return [];
            var lista = JSON.parse(bruto);
            if (!Array.isArray(lista)) return [];
            var corte = Date.now() - VALIDADE_MS;
            var recentes = lista.filter(function (evento) { return Number(evento?.ts) >= corte; });
            if (recentes.length !== lista.length) salvar(recentes);
            return recentes;
        } catch (e) {
            return [];
        }
    }

    function salvar(lista) {
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(lista.slice(0, LIMITE_ITENS)));
        } catch (e) {
            /* Ignora quando o navegador bloqueia armazenamento local */
        }
    }

    function notificar() {
        try {
            window.dispatchEvent(new CustomEvent('circuito:nav-historico-atualizado'));
        } catch (e) {}
    }

    function registrar(evento) {
        if (!evento || !evento.titulo) return;
        var agora = Date.now();
        var lista = listar();
        var primeiro = lista[0];
        if (
            primeiro &&
            primeiro.titulo === evento.titulo &&
            (primeiro.descricao || '') === (evento.descricao || '') &&
            Math.abs(agora - Number(primeiro.ts || 0)) < 2000
        ) {
            return;
        }
        lista.unshift({
            id: 'nav_' + agora + '_' + Math.floor(Math.random() * 1000),
            ts: agora,
            titulo: String(evento.titulo),
            descricao: String(evento.descricao || ''),
            categoria: String(evento.categoria || 'Navegador'),
            tom: String(evento.tom || 'neutro'),
            data_hora_fmt: formatarAgora(new Date(agora)),
        });
        salvar(lista);
        notificar();
    }

    function limpar() {
        try {
            window.localStorage.removeItem(STORAGE_KEY);
        } catch (e) {}
        notificar();
    }

    window.circuitoHistoricoNavegador = {
        registrar: registrar,
        listar: listar,
        limpar: limpar,
    };

    /* Captura entrada no modo de visualização (Estudante / Laboratorista) */
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!(form instanceof HTMLFormElement)) return;
        var action = form.getAttribute('action') || '';
        if (action.indexOf('visualizar.php') === -1) return;
        var campoModo = form.querySelector('input[name="visualizacao"]');
        var modo = campoModo ? String(campoModo.value || '') : '';
        if (modo === 'estudante') {
            registrar({
                titulo: 'Abriu modo Estudante',
                descricao: 'Entrou na visualização do painel do estudante.',
                categoria: 'Visualização',
                tom: 'info',
            });
        } else if (modo === 'laboratorista') {
            registrar({
                titulo: 'Abriu modo Laboratorista',
                descricao: 'Entrou na visualização do painel do laboratorista.',
                categoria: 'Visualização',
                tom: 'info',
            });
        }
    }, true);

    /* Captura consultas de lista de relatórios no navegador (sem gravar no BD) */
    var caminho = (window.location.pathname || '').replace(/\\/g, '/');
    if (caminho.indexOf('/pages_admin/relatorios.php') !== -1) {
        var params = new URLSearchParams(window.location.search || '');
        var view = params.get('view') || 'recebidos';
        if (view === 'recebidos' || view === 'arquivados' || view === 'historico') {
            var rotulosLista = {
                recebidos: 'Recebidos',
                arquivados: 'Arquivados',
                historico: 'Histórico gerencial',
            };
            var rotulosTipo = {
                estoque: 'Estoque',
                emprestimos: 'Empréstimos',
                gerencial: 'Gerencial',
            };
            var tipo = params.get('tipo') || '';
            var desc = 'Aba: ' + (rotulosLista[view] || view);
            if (tipo && rotulosTipo[tipo]) {
                desc += ' · Tipo: ' + rotulosTipo[tipo];
            }
            registrar({
                titulo: 'Consultou lista de relatórios',
                descricao: desc,
                categoria: 'Consulta',
                tom: 'neutro',
            });
        }
    }
})();
