/*
 * Editor de especificações técnicas.
 *
 * Marcação esperada:
 *   <div class="spec-editor" data-spec-editor data-max-linhas="4" data-max-caracteres="60">
 *       <textarea name="especificacoes" hidden></textarea>
 *   </div>
 *
 * O textarea oculto guarda as linhas separadas por "\n" e é o que o formulário envia.
 * Enter cria uma nova linha (até o limite); Backspace numa linha vazia a remove.
 * Para recarregar o editor após alterar o textarea por código, dispare
 * o evento "especificacoes:sincronizar" no textarea.
 */
(() => {
    'use strict';

    function montar(raiz) {
        if (raiz.dataset.specMontado === '1') return;
        raiz.dataset.specMontado = '1';

        const campo = raiz.querySelector('textarea');
        const maxLinhas = Math.max(1, Number(raiz.dataset.maxLinhas || 4));
        const maxCaracteres = Math.max(1, Number(raiz.dataset.maxCaracteres || 60));
        const exemplos = ['Ex.: Tensão de operação: 5V', 'Ex.: Corrente máxima: 20 mA', 'Ex.: Dimensões: 15 x 15 cm', 'Ex.: Compatível com Arduino'];

        const lista = document.createElement('ul');
        lista.className = 'spec-lista';
        const rodape = document.createElement('div');
        rodape.className = 'spec-rodape';
        const adicionar = document.createElement('button');
        adicionar.type = 'button';
        adicionar.className = 'spec-adicionar';
        const dica = document.createElement('span');
        dica.className = 'spec-dica';
        dica.textContent = 'Pressione Enter para adicionar outra linha.';
        rodape.append(adicionar, dica);
        raiz.append(lista, rodape);

        const linhas = () => Array.from(lista.querySelectorAll('.spec-input'));

        function sincronizarCampo() {
            const valor = linhas().map(input => input.value.replace(/\s+/g, ' ').trim()).filter(Boolean).join('\n');
            if (campo.value !== valor) {
                campo.value = valor;
                campo.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }

        function atualizarEstado() {
            const total = linhas().length;
            adicionar.disabled = total >= maxLinhas;
            adicionar.textContent = '+ Adicionar linha (' + total + '/' + maxLinhas + ')';
            lista.querySelectorAll('.spec-linha').forEach((item, indice) => {
                const input = item.querySelector('.spec-input');
                const tamanho = input.value.length;
                item.querySelector('.spec-chars').textContent = tamanho + '/' + maxCaracteres;
                item.classList.toggle('excedeu', tamanho > maxCaracteres);
                input.placeholder = exemplos[indice] || 'Ex.: Outra característica';
                input.setAttribute('aria-label', 'Especificação ' + (indice + 1) + ' de ' + maxLinhas);
                item.querySelector('.spec-remover').hidden = total <= 1 && input.value === '';
            });
        }

        function criarLinha(valor, depoisDe) {
            const item = document.createElement('li');
            item.className = 'spec-linha';
            const seta = document.createElement('span');
            seta.className = 'spec-seta';
            seta.setAttribute('aria-hidden', 'true');
            seta.textContent = '→';
            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'spec-input';
            input.maxLength = maxCaracteres;
            input.value = valor || '';
            input.autocomplete = 'off';
            const contador = document.createElement('span');
            contador.className = 'spec-chars';
            const remover = document.createElement('button');
            remover.type = 'button';
            remover.className = 'spec-remover';
            remover.setAttribute('aria-label', 'Remover linha');
            remover.textContent = '×';
            item.append(seta, input, contador, remover);

            if (depoisDe) depoisDe.after(item);
            else lista.append(item);

            input.addEventListener('input', () => { sincronizarCampo(); atualizarEstado(); });
            input.addEventListener('paste', evento => {
                const texto = (evento.clipboardData || window.clipboardData)?.getData('text') || '';
                if (!/[\r\n]/.test(texto)) return;
                evento.preventDefault();
                const coladas = texto.split(/\r?\n/).map(l => l.replace(/\s+/g, ' ').trim()).filter(Boolean);
                if (!coladas.length) return;
                input.value = (input.value + coladas[0]).slice(0, maxCaracteres);
                let ref = item;
                for (let i = 1; i < coladas.length && linhas().length < maxLinhas; i++) {
                    const nova = criarLinha(coladas[i].slice(0, maxCaracteres), ref);
                    ref = nova.closest('.spec-linha');
                    nova.focus();
                }
                sincronizarCampo();
                atualizarEstado();
            });
            input.addEventListener('keydown', evento => {
                if (evento.key === 'Enter') {
                    evento.preventDefault();
                    if (linhas().length < maxLinhas && input.value.trim() !== '') {
                        criarLinha('', item).focus();
                        atualizarEstado();
                    } else if (item.nextElementSibling) {
                        item.nextElementSibling.querySelector('.spec-input')?.focus();
                    }
                } else if (evento.key === 'Backspace' && input.value === '' && linhas().length > 1) {
                    evento.preventDefault();
                    const anterior = item.previousElementSibling || item.nextElementSibling;
                    item.remove();
                    sincronizarCampo();
                    atualizarEstado();
                    const alvo = anterior?.querySelector('.spec-input');
                    if (alvo) { alvo.focus(); alvo.setSelectionRange(alvo.value.length, alvo.value.length); }
                }
            });
            remover.addEventListener('click', () => {
                if (linhas().length <= 1) {
                    input.value = '';
                    input.focus();
                } else {
                    const vizinho = item.previousElementSibling || item.nextElementSibling;
                    item.remove();
                    vizinho?.querySelector('.spec-input')?.focus();
                }
                sincronizarCampo();
                atualizarEstado();
            });
            return input;
        }

        function renderizar() {
            lista.innerHTML = '';
            const valores = campo.value.split(/\r?\n/).map(linha => linha.trim()).filter(Boolean).slice(0, maxLinhas);
            if (valores.length === 0) valores.push('');
            valores.forEach(valor => criarLinha(valor));
            atualizarEstado();
        }

        adicionar.addEventListener('click', () => {
            if (linhas().length >= maxLinhas) return;
            const ultima = lista.lastElementChild;
            const vazia = linhas().find(input => input.value.trim() === '');
            (vazia || criarLinha('', ultima)).focus();
            atualizarEstado();
        });

        campo.addEventListener('especificacoes:sincronizar', renderizar);
        renderizar();
    }

    function montarTodos(contexto) {
        (contexto || document).querySelectorAll('[data-spec-editor]').forEach(montar);
    }

    window.CircuitoEspecificacoes = { montar, montarTodos };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => montarTodos());
    else montarTodos();
})();
