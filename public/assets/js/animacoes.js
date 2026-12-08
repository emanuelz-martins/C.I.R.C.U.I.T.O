(function () {
    'use strict';

    const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function posicionarThumb(container, thumb, alvo, instant) {
        if (!container || !thumb) return;
        if (!alvo) {
            thumb.classList.remove('is-visible');
            return;
        }
        const rectC = container.getBoundingClientRect();
        const rectA = alvo.getBoundingClientRect();
        const left = rectA.left - rectC.left;
        const width = rectA.width;
        if (width <= 0) return;

        if (instant || reducedMotion) {
            thumb.classList.add('is-instant');
        } else {
            thumb.classList.remove('is-instant');
        }
        thumb.style.width = width + 'px';
        thumb.style.transform = 'translateX(' + left + 'px)';
        thumb.classList.add('is-visible');
        if (instant && !reducedMotion) {
            void thumb.offsetWidth;
            thumb.classList.remove('is-instant');
        }
    }

    function iniciarSwitchesAnimados() {
        document.querySelectorAll('[data-animated-switch]').forEach(nav => {
            const thumb = nav.querySelector('.report-switch-thumb');
            if (!thumb) return;
            nav.classList.add('has-thumb');

            const chaveStorage = 'circuito_switch_' + (nav.dataset.animatedSwitch || 'default');
            const ativo = nav.querySelector('a[aria-current="page"]');

            let prev = null;
            try {
                const raw = sessionStorage.getItem(chaveStorage);
                if (raw) {
                    prev = JSON.parse(raw);
                    sessionStorage.removeItem(chaveStorage);
                }
            } catch (_) {}

            if (ativo && prev && typeof prev.left === 'number' && typeof prev.width === 'number' && !reducedMotion) {
                thumb.classList.add('is-instant', 'is-visible');
                thumb.style.width = prev.width + 'px';
                thumb.style.transform = 'translateX(' + prev.left + 'px)';
                void thumb.offsetWidth;
                requestAnimationFrame(() => {
                    posicionarThumb(nav, thumb, ativo, false);
                });
            } else {
                posicionarThumb(nav, thumb, ativo, true);
            }

            nav.querySelectorAll('a').forEach(link => {
                link.addEventListener('click', () => {
                    const atual = nav.querySelector('a[aria-current="page"]');
                    if (atual) {
                        const rc = nav.getBoundingClientRect();
                        const ra = atual.getBoundingClientRect();
                        try {
                            sessionStorage.setItem(chaveStorage, JSON.stringify({
                                left: ra.left - rc.left,
                                width: ra.width,
                            }));
                        } catch (_) {}
                    }
                    posicionarThumb(nav, thumb, link, false);
                });
            });

            window.addEventListener('resize', () => {
                posicionarThumb(nav, thumb, nav.querySelector('a[aria-current="page"]'), true);
            });
        });
    }

    function iniciarAbasNotificacoes() {
        document.querySelectorAll('.notif-tabs').forEach(tabs => {
            const buttons = tabs.querySelectorAll('.notif-tab');
            if (buttons.length < 2) return;

            const thumb = document.createElement('span');
            thumb.className = 'notif-tab-thumb';
            thumb.setAttribute('aria-hidden', 'true');
            tabs.prepend(thumb);
            tabs.classList.add('has-thumb');

            const atualizar = instant => {
                const selecionado = tabs.querySelector('.notif-tab[aria-selected="true"]');
                posicionarThumb(tabs, thumb, selecionado, instant);
            };

            atualizar(true);

            const observer = new MutationObserver(() => atualizar(false));
            buttons.forEach(btn => {
                observer.observe(btn, { attributes: true, attributeFilter: ['aria-selected'] });
            });
            if (typeof ResizeObserver === 'function') {
                const ro = new ResizeObserver(() => atualizar(false));
                ro.observe(tabs);
                buttons.forEach(btn => ro.observe(btn));
            }
            window.addEventListener('resize', () => atualizar(true));
        });
    }

    function boot() {
        iniciarSwitchesAnimados();
        iniciarAbasNotificacoes();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
