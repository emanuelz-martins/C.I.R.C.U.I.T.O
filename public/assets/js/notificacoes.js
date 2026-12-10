(() => {
    const page = document.querySelector('[data-notificacoes-page]');
    if (!page) return;
    const tabs = [...page.querySelectorAll('[role="tab"]')];
    const erro = page.querySelector('[data-notif-error]');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const timersVisual = new WeakMap();

    function aplicarLeituraVisual(cards) {
        cards.forEach(card => {
            if (!card.isConnected) return;
            card.classList.add('lida');
            const dot = card.querySelector('.dot-new');
            if (dot) {
                dot.style.opacity = '0';
                setTimeout(() => dot.remove(), 350);
            }
        });
    }

    async function marcarPainelVisivel() {
        if (document.hidden) return;
        const painel = page.querySelector('.notif-panel:not([hidden])');
        if (!painel || painel.dataset.lidasSolicitadas === 'true') return;
        const grupo = painel.dataset.grupo;
        if (!grupo) return;

        const naoLidas = [...painel.querySelectorAll('.notif-card:not(.lida)')];
        if (naoLidas.length === 0) {
            painel.dataset.lidasSolicitadas = 'true';
            return;
        }

        const ids = naoLidas.map(card => card.dataset.notifId).filter(Boolean);
        painel.dataset.lidasSolicitadas = 'true';

        try {
            const fd = new FormData();
            fd.append('acao', 'marcar_grupo_lidas');
            fd.append('grupo', grupo);
            if (ids.length > 0) fd.append('ids', ids.join(','));
            const res = await fetch(page.dataset.actionUrl, {
                method: 'POST',
                body: fd,
                headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
                keepalive: true,
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                delete painel.dataset.lidasSolicitadas;
                return;
            }
            document.dispatchEvent(new CustomEvent('notificacoes:atualizadas', { detail: data.resumo }));
            const timerAnterior = timersVisual.get(painel);
            if (timerAnterior) clearTimeout(timerAnterior);
            const timer = setTimeout(() => {
                aplicarLeituraVisual(naoLidas);
                timersVisual.delete(painel);
            }, 900);
            timersVisual.set(painel, timer);
        } catch {
            delete painel.dataset.lidasSolicitadas;
        }
    }

    function selecionar(tab, atualizarUrl = true) {
        const painelAnterior = page.querySelector('.notif-panel:not([hidden])');
        if (painelAnterior && timersVisual.has(painelAnterior)) {
            clearTimeout(timersVisual.get(painelAnterior));
            timersVisual.delete(painelAnterior);
            aplicarLeituraVisual([...painelAnterior.querySelectorAll('.notif-card:not(.lida)')]);
        }

        tabs.forEach(item => {
            const ativa = item === tab;
            item.setAttribute('aria-selected', String(ativa));
            item.tabIndex = ativa ? 0 : -1;
            document.getElementById(item.getAttribute('aria-controls')).hidden = !ativa;
        });
        if (atualizarUrl) history.replaceState(null, '', location.pathname + location.search + (tab.id === 'tab-avisos' ? '#avisos' : '#pedidos'));
        marcarPainelVisivel();
    }

    const hashTab = tabs.find(tab => tab.id === (location.hash === '#pedidos' ? 'tab-automaticas' : location.hash === '#avisos' ? 'tab-avisos' : ''));
    if (hashTab) selecionar(hashTab, false);
    else marcarPainelVisivel();

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) marcarPainelVisivel();
    });

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selecionar(tab));
        tab.addEventListener('keydown', e => {
            let proximo;
            if (e.key === 'ArrowRight') proximo = tabs[(index + 1) % tabs.length];
            if (e.key === 'ArrowLeft') proximo = tabs[(index + tabs.length - 1) % tabs.length];
            if (e.key === 'Home') proximo = tabs[0];
            if (e.key === 'End') proximo = tabs[tabs.length - 1];
            if (!proximo) return;
            e.preventDefault();
            selecionar(proximo);
            proximo.focus();
        });
    });

    const emailDialog = page.querySelector('[data-notif-email-dialog]');
    const emailAddress = emailDialog.querySelector('[data-notif-email-address]');
    const emailFeedback = emailDialog.querySelector('[data-notif-email-feedback]');
    const emailApp = emailDialog.querySelector('[data-notif-email-app]');
    const emailGmail = emailDialog.querySelector('[data-notif-email-gmail]');
    const emailTitle = emailDialog.querySelector('#notif-email-title');

    page.addEventListener('click', event => {
        const link = event.target.closest('[data-notif-email]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !emailDialog.showModal) return;
        event.preventDefault();

        const destinatario = link.dataset.notifEmail;
        const assunto = new URL(link.href).searchParams.get('subject');
        const gmail = new URL('https://mail.google.com/mail/');
        gmail.search = new URLSearchParams({ view: 'cm', fs: '1', to: destinatario, su: assunto });

        emailTitle.textContent = `E-mail de ${link.dataset.notifEmailNome}`;
        emailAddress.value = destinatario;
        emailGmail.href = gmail.href;
        emailApp.href = link.href;
        emailFeedback.textContent = '';
        emailDialog.showModal();
    });

    emailDialog.querySelector('[data-notif-email-copy]').addEventListener('click', async () => {
        const endereco = emailAddress.value;
        try {
            await navigator.clipboard.writeText(endereco);
            if (emailDialog.open && emailAddress.value === endereco) emailFeedback.textContent = 'Endereço copiado.';
        } catch {
            if (!emailDialog.open || emailAddress.value !== endereco) return;
            emailAddress.focus();
            emailAddress.select();
            emailFeedback.textContent = 'Endereço selecionado. Copie pelo teclado ou pelo menu.';
        }
    });

    page.addEventListener('click', async e => {
        const botao = e.target.closest('button[data-acao]');
        if (!botao || botao.disabled) return;
        const card = botao.closest('.notif-card');
        if (card.dataset.ocupada) return;
        card.dataset.ocupada = 'true';
        const botoes = [...card.querySelectorAll('button')];
        botoes.forEach(item => { item.disabled = true; });
        erro.textContent = '';
        try {
            const fd = new FormData();
            fd.append('acao', botao.dataset.acao);
            fd.append('id', botao.dataset.id);
            const res = await fetch(page.dataset.actionUrl, { method: 'POST', body: fd, headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken } });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.erro || data.mensagem || 'Não foi possível atualizar a notificação. Tente novamente.');
            if (botao.dataset.acao === 'marcar_lida') {
                aplicarLeituraVisual([card]);
            } else {
                const painel = card.closest('.notif-panel');
                card.remove();
                painel.querySelector('.notif-empty').hidden = Boolean(painel.querySelector('.notif-card'));
            }
            document.dispatchEvent(new CustomEvent('notificacoes:atualizadas', { detail: data.resumo }));
        } catch (err) {
            erro.textContent = err instanceof TypeError ? 'Não foi possível conectar. Tente novamente.' : err.message;
        } finally {
            delete card.dataset.ocupada;
            botoes.forEach(item => { item.disabled = false; });
        }
    });
})();
