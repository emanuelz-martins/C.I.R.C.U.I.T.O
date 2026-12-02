const recorteFotoPerfil = (() => {
    const dialog = document.getElementById('recorteFotoPerfil');
    const palco = dialog.querySelector('.recorte-foto-palco');
    const carregando = dialog.querySelector('.recorte-foto-carregando');
    const moldura = dialog.querySelector('.recorte-foto-imagem');
    const origem = dialog.querySelector('.recorte-foto-origem');
    const area = dialog.querySelector('.recorte-foto-area');
    const previa = dialog.querySelector('.recorte-foto-previa canvas');
    const zoom = dialog.querySelector('input[type="range"]');
    const mensagem = dialog.querySelector('.recorte-foto-erro');
    const usar = dialog.querySelector('[data-recorte-usar]');
    const cancelar = dialog.querySelector('[data-recorte-cancelar]');
    const formatos = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    let sessao = null;
    let gesto = null;

    const limitar = (valor, min, max) => Math.min(max, Math.max(min, valor));

    function dimensionar() {
        if (!sessao?.corte) return;
        const { largura, altura } = sessao;
        const escala = Math.min(palco.clientWidth / largura, palco.clientHeight / altura);
        moldura.style.width = `${largura * escala}px`;
        moldura.style.height = `${altura * escala}px`;
    }

    function desenharPrevia() {
        const { corte, largura, altura, lado, minimo } = sessao;
        area.style.left = `${100 * corte.x / largura}%`;
        area.style.top = `${100 * corte.y / altura}%`;
        area.style.width = `${100 * corte.lado / largura}%`;
        area.style.height = `${100 * corte.lado / altura}%`;
        zoom.value = lado === minimo ? 0 : Math.round(100 * (lado - corte.lado) / (lado - minimo));

        const escalaX = origem.width / largura;
        const escalaY = origem.height / altura;
        const contexto = previa.getContext('2d');
        contexto.clearRect(0, 0, previa.width, previa.height);
        contexto.drawImage(origem, corte.x * escalaX, corte.y * escalaY, corte.lado * escalaX, corte.lado * escalaY,
            0, 0, previa.width, previa.height);
    }

    function posicionar(x, y, lado) {
        sessao.corte = {
            x: limitar(x, 0, sessao.largura - lado),
            y: limitar(y, 0, sessao.altura - lado),
            lado,
        };
        desenharPrevia();
    }

    function mostrarErro(texto) {
        mensagem.textContent = texto;
        mensagem.hidden = false;
    }

    function prepararImagem(atual) {
        if (sessao !== atual || !dialog.open) return;
        const largura = atual.imagem.naturalWidth;
        const altura = atual.imagem.naturalHeight;
        const lado = Math.min(largura, altura);
        if (!lado) {
            mostrarErro('Não foi possível abrir essa imagem. Escolha outra foto.');
            return;
        }
        const escala = Math.min(1, 1200 / Math.max(largura, altura));
        origem.width = Math.max(1, Math.round(largura * escala));
        origem.height = Math.max(1, Math.round(altura * escala));
        origem.getContext('2d').drawImage(atual.imagem, 0, 0, origem.width, origem.height);
        const minimo = Math.max(1, lado / 8);
        const ladoInicial = Math.max(minimo, lado * .84);
        Object.assign(atual, { largura, altura, lado, minimo });
        moldura.hidden = false;
        carregando.hidden = true;
        palco.setAttribute('aria-busy', 'false');
        zoom.disabled = lado === minimo;
        usar.disabled = false;
        posicionar((largura - ladoInicial) / 2, (altura - ladoInicial) / 2, ladoInicial);
        dimensionar();
    }

    function selecionar(input) {
        const arquivo = input.files?.[0];
        input.value = '';
        if (!arquivo || sessao) return Promise.resolve(null);
        if ((arquivo.type && !formatos.includes(arquivo.type)) || arquivo.size > 5 * 1024 * 1024) {
            return Promise.reject(new Error('Use uma imagem JPG, PNG, WEBP ou GIF de até 5 MB.'));
        }

        return new Promise((resolver) => {
            const atual = { imagem: new Image(), url: URL.createObjectURL(arquivo), resolver };
            sessao = atual;
            mensagem.hidden = true;
            moldura.hidden = true;
            carregando.hidden = false;
            palco.setAttribute('aria-busy', 'true');
            usar.disabled = true;
            zoom.disabled = true;
            zoom.value = 0;
            dialog.showModal();
            atual.imagem.onload = () => {
                try { prepararImagem(atual); }
                catch { atual.imagem.onerror(); }
            };
            atual.imagem.onerror = () => {
                if (sessao !== atual || !dialog.open) return;
                carregando.hidden = true;
                palco.setAttribute('aria-busy', 'false');
                mostrarErro('Não foi possível abrir essa imagem. Escolha outra foto.');
            };
            atual.imagem.src = atual.url;
        });
    }

    new ResizeObserver(dimensionar).observe(palco);
    cancelar.addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        if (!sessao) return;
        const atual = sessao;
        sessao = null;
        gesto = null;
        URL.revokeObjectURL(atual.url);
        origem.width = 0;
        previa.getContext('2d').clearRect(0, 0, previa.width, previa.height);
        atual.resolver(atual.resultado ?? null);
    });

    area.addEventListener('pointerdown', (evento) => {
        if (!sessao?.corte || gesto || (evento.pointerType === 'mouse' && evento.button !== 0)) return;
        evento.preventDefault();
        const retangulo = moldura.getBoundingClientRect();
        const canto = evento.target.dataset.canto ?? '';
        gesto = {
            id: evento.pointerId, x: evento.clientX, y: evento.clientY, corte: sessao.corte, canto,
            escalaX: sessao.largura / retangulo.width, escalaY: sessao.altura / retangulo.height,
        };
        area.focus({ preventScroll: true });
        area.setPointerCapture(evento.pointerId);
    });

    area.addEventListener('pointermove', (evento) => {
        if (!gesto || evento.pointerId !== gesto.id) return;
        const { corte, canto } = gesto;
        const dx = (evento.clientX - gesto.x) * gesto.escalaX;
        const dy = (evento.clientY - gesto.y) * gesto.escalaY;
        if (!canto) {
            posicionar(corte.x + dx, corte.y + dy, corte.lado);
            return;
        }
        const oeste = canto.endsWith('w');
        const norte = canto.startsWith('n');
        const ancoraX = oeste ? corte.x + corte.lado : corte.x;
        const ancoraY = norte ? corte.y + corte.lado : corte.y;
        const maximo = Math.min(oeste ? ancoraX : sessao.largura - ancoraX, norte ? ancoraY : sessao.altura - ancoraY);
        const delta = ((oeste ? -dx : dx) + (norte ? -dy : dy)) / 2;
        const lado = limitar(corte.lado + delta, sessao.minimo, maximo);
        posicionar(oeste ? ancoraX - lado : ancoraX, norte ? ancoraY - lado : ancoraY, lado);
    });

    area.addEventListener('lostpointercapture', () => { gesto = null; });
    area.addEventListener('keydown', (evento) => {
        const direcao = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[evento.key];
        if (!direcao || !sessao?.corte) return;
        evento.preventDefault();
        const { x, y, lado } = sessao.corte;
        const passo = Math.max(1, lado * (evento.shiftKey ? .12 : .025));
        posicionar(x + direcao[0] * passo, y + direcao[1] * passo, lado);
    });

    zoom.addEventListener('input', () => {
        const corte = sessao.corte;
        const lado = sessao.lado - (sessao.lado - sessao.minimo) * Number(zoom.value) / 100;
        posicionar(corte.x + (corte.lado - lado) / 2, corte.y + (corte.lado - lado) / 2, lado);
    });

    usar.addEventListener('click', () => {
        const atual = sessao;
        if (!atual?.corte || usar.disabled) return;
        usar.disabled = true;
        mensagem.hidden = true;
        try {
            const { x, y, lado } = atual.corte;
            const arquivo = document.createElement('canvas');
            arquivo.width = arquivo.height = Math.min(512, Math.max(1, Math.round(lado)));
            const contexto = arquivo.getContext('2d');
            contexto.imageSmoothingQuality = 'high';
            contexto.drawImage(atual.imagem, x, y, lado, lado, 0, 0, arquivo.width, arquivo.height);
            arquivo.toBlob((blob) => {
                if (sessao !== atual || !dialog.open) return;
                if (!blob) {
                    usar.disabled = false;
                    mostrarErro('Não foi possível gerar o recorte. Tente novamente.');
                    return;
                }
                atual.resultado = new File([blob], blob.type === 'image/webp' ? 'perfil.webp' : 'perfil.png', { type: blob.type });
                dialog.close();
            }, 'image/webp', .92);
        } catch {
            usar.disabled = false;
            mostrarErro('Não foi possível gerar o recorte. Tente novamente.');
        }
    });

    function rascunho(mostrarPrevia) {
        let arquivo = null;
        let url = '';
        function limpar() {
            if (url) URL.revokeObjectURL(url);
            arquivo = null;
            url = '';
        }
        return {
            get arquivo() { return arquivo; },
            definir(novo) {
                limpar();
                arquivo = novo;
                url = URL.createObjectURL(novo);
                mostrarPrevia(url);
            },
            limpar,
        };
    }

    return { selecionar, rascunho, aberto: () => dialog.open };
})();
