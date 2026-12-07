(function (global) {
    'use strict';

    const MESES_PT = [
        'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho',
        'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro',
    ];
    const DIAS_SEMANA = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    function normalizarIso(raw) {
        const txt = String(raw || '').trim();
        if (!txt || txt.startsWith('0000-00-00')) return '';
        const m = txt.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (m) return `${m[1]}-${m[2]}-${m[3]}`;
        const br = txt.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
        if (br) return `${br[3]}-${br[2]}-${br[1]}`;
        return '';
    }

    function isoParaUtcMs(iso) {
        const m = normalizarIso(iso).match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!m) return null;
        return Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    }

    function formatarBr(iso) {
        const n = normalizarIso(iso);
        if (!n) return '';
        const [ano, mes, dia] = n.split('-');
        return `${dia}/${mes}/${ano}`;
    }

    function calcularPrazoDias(inicioRaw, fimRaw) {
        const inicioMs = isoParaUtcMs(inicioRaw);
        const fimMs = isoParaUtcMs(fimRaw);
        if (inicioMs === null || fimMs === null || fimMs < inicioMs) {
            return null;
        }
        const diff = Math.round((fimMs - inicioMs) / 86400000);
        return {
            dias: diff === 0 ? 1 : diff,
            mesmoDia: diff === 0,
        };
    }

    function formatarPrazoDias(info, fallback) {
        if (info && typeof info.dias === 'number' && info.dias > 0) {
            if (info.mesmoDia) return '1 dia (mesmo dia)';
            return `${info.dias} ${info.dias === 1 ? 'dia' : 'dias'}`;
        }
        return (fallback && String(fallback).trim()) || 'Não informado';
    }

    function escapar(texto) {
        return String(texto ?? '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function isoDeData(ano, mesZero, dia) {
        const m = String(mesZero + 1).padStart(2, '0');
        const d = String(dia).padStart(2, '0');
        return `${ano}-${m}-${d}`;
    }

    function renderizarCalendarioPedido(containerEl, opts) {
        if (!containerEl) return { ok: false };

        const inicioIso = normalizarIso(opts && opts.inicioIso);
        const fimIso = normalizarIso(opts && opts.fimIso);
        const hojeIso = normalizarIso(opts && opts.hojeIso);
        const atrasado = Boolean(opts && opts.atrasado);
        const diasAtraso = Number((opts && opts.diasAtraso) || 0);
        const inicioLabel = (opts && opts.inicioLabel) || 'Retirada prevista';
        const fimLabel = (opts && opts.fimLabel) || 'Devolução prevista';

        if (!inicioIso || !fimIso || fimIso < inicioIso) {
            containerEl.innerHTML = '';
            return { ok: false };
        }

        const prazoInfo = calcularPrazoDias(inicioIso, fimIso);
        const prazoTexto = formatarPrazoDias(prazoInfo, '');
        const [inicioAno, inicioMes] = inicioIso.split('-').map(Number);
        const [fimAno, fimMes] = fimIso.split('-').map(Number);

        let mesAtualAno = inicioAno;
        let mesAtualZero = inicioMes - 1;

        const cruzaMeses = inicioAno !== fimAno || inicioMes !== fimMes;
        const mostrarAtrasoNoCal = atrasado && hojeIso !== '' && hojeIso > fimIso;

        function desenhar() {
            const primeiroDiaSemana = new Date(Date.UTC(mesAtualAno, mesAtualZero, 1)).getUTCDay();
            const totalDiasMes = new Date(Date.UTC(mesAtualAno, mesAtualZero + 1, 0)).getUTCDate();
            const nomeMes = `${MESES_PT[mesAtualZero]} de ${mesAtualAno}`;

            let celulasHtml = '';
            for (let i = 0; i < primeiroDiaSemana; i++) {
                celulasHtml += '<span class="pedido-cal-day is-empty" aria-hidden="true"></span>';
            }

            for (let dia = 1; dia <= totalDiasMes; dia++) {
                const iso = isoDeData(mesAtualAno, mesAtualZero, dia);
                const classes = ['pedido-cal-day'];
                const dicas = [];

                const ehInicio = iso === inicioIso;
                const ehFim = iso === fimIso;
                const noIntervalo = iso >= inicioIso && iso <= fimIso;
                const emAtrasoDia = mostrarAtrasoNoCal && iso > fimIso && iso <= hojeIso;

                if (noIntervalo) classes.push('is-range');
                if (ehInicio) {
                    classes.push('is-start');
                    dicas.push(`${inicioLabel}: ${formatarBr(iso)}`);
                }
                if (ehFim) {
                    classes.push('is-end');
                    dicas.push(`${fimLabel}: ${formatarBr(iso)}`);
                }
                if (noIntervalo && !ehInicio && !ehFim) {
                    dicas.push(`Dentro do período solicitado (${formatarBr(iso)})`);
                }
                if (emAtrasoDia) {
                    classes.push('is-overdue');
                    dicas.push(`Em atraso (${formatarBr(iso)})`);
                }
                if (hojeIso !== '' && iso === hojeIso) {
                    classes.push('is-today');
                    dicas.push('Hoje');
                }

                const titleAttr = dicas.length ? ` title="${escapar(dicas.join(' · '))}"` : '';
                celulasHtml += `<span class="${classes.join(' ')}"${titleAttr}>${dia}</span>`;
            }

            const estaNoMesInicio = mesAtualAno === inicioAno && mesAtualZero === (inicioMes - 1);
            const estaNoMesFim = mesAtualAno === fimAno && mesAtualZero === (fimMes - 1);
            let jumpHtml = '';
            if (cruzaMeses && estaNoMesInicio) {
                jumpHtml = `<button type="button" class="pedido-cal-jump" data-cal-jump="fim">Ir para devolução (${escapar(MESES_PT[fimMes - 1])}) →</button>`;
            } else if (!estaNoMesInicio) {
                jumpHtml = `<button type="button" class="pedido-cal-jump" data-cal-jump="inicio">← Voltar ao início (${escapar(MESES_PT[inicioMes - 1])})</button>`;
            } else if (mostrarAtrasoNoCal && !estaNoMesFim) {
                jumpHtml = `<button type="button" class="pedido-cal-jump" data-cal-jump="fim">Ver devolução →</button>`;
            }

            const legendaAtrasoHtml = mostrarAtrasoNoCal
                ? `<span class="pedido-cal-legend-item"><span class="pedido-cal-dot overdue"></span>Em atraso (${diasAtraso > 0 ? `${diasAtraso} ${diasAtraso === 1 ? 'dia' : 'dias'}` : 'vencido'})</span>`
                : '';

            containerEl.innerHTML = `
                <p class="pedido-cal-desc">
                    Período preenchido em verde: <strong>${escapar(formatarBr(inicioIso))}</strong> (${escapar(inicioLabel.toLowerCase())}) até <strong>${escapar(formatarBr(fimIso))}</strong> (${escapar(fimLabel.toLowerCase())}) — <strong>${escapar(prazoTexto)}</strong>.
                </p>
                <div class="pedido-cal-card">
                    <div class="pedido-cal-nav">
                        <button type="button" class="pedido-cal-nav-btn" data-cal-nav="-1" aria-label="Mês anterior">‹</button>
                        <span class="pedido-cal-month">${escapar(nomeMes)}</span>
                        <button type="button" class="pedido-cal-nav-btn" data-cal-nav="1" aria-label="Próximo mês">›</button>
                    </div>
                    <div class="pedido-cal-weekdays" aria-hidden="true">
                        ${DIAS_SEMANA.map(d => `<span class="pedido-cal-weekday">${d}</span>`).join('')}
                    </div>
                    <div class="pedido-cal-grid">${celulasHtml}</div>
                    <div class="pedido-cal-footer">
                        <div class="pedido-cal-legend">
                            <span class="pedido-cal-legend-item"><span class="pedido-cal-dot edge"></span>Início / Devolução</span>
                            <span class="pedido-cal-legend-item"><span class="pedido-cal-dot range"></span>Dias solicitados</span>
                            ${legendaAtrasoHtml}
                        </div>
                        ${jumpHtml}
                    </div>
                </div>
            `;

            containerEl.querySelectorAll('[data-cal-nav]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const delta = Number(btn.getAttribute('data-cal-nav') || '0');
                    mesAtualZero += delta;
                    if (mesAtualZero < 0) {
                        mesAtualZero = 11;
                        mesAtualAno -= 1;
                    } else if (mesAtualZero > 11) {
                        mesAtualZero = 0;
                        mesAtualAno += 1;
                    }
                    desenhar();
                });
            });

            const jumpBtn = containerEl.querySelector('[data-cal-jump]');
            if (jumpBtn) {
                jumpBtn.addEventListener('click', function () {
                    if (jumpBtn.getAttribute('data-cal-jump') === 'fim') {
                        mesAtualAno = fimAno;
                        mesAtualZero = fimMes - 1;
                    } else {
                        mesAtualAno = inicioAno;
                        mesAtualZero = inicioMes - 1;
                    }
                    desenhar();
                });
            }
        }

        desenhar();
        return { ok: true, prazoTexto: prazoTexto, prazoInfo: prazoInfo };
    }

    function configurarInfoFinalizado(btnEl, boxEl, opts) {
        if (!btnEl || !boxEl) return;
        const ehFinalizado = String((opts && opts.statusRaw) || '') === 'finalizado';
        btnEl.classList.remove('tem-ocorrencia', 'tem-dano');
        btnEl.setAttribute('aria-expanded', 'false');
        boxEl.hidden = true;
        boxEl.innerHTML = '';

        if (!ehFinalizado) {
            btnEl.hidden = true;
            btnEl.onclick = null;
            return;
        }

        const itens = Array.isArray(opts && opts.itens) ? opts.itens : [];
        const avaliacao = (opts && opts.avaliacao) || null;
        const estadosMap = {
            'ok': { label: 'Sem problemas', cls: 'ok', gravidade: 0 },
            'sem-problemas': { label: 'Sem problemas', cls: 'ok', gravidade: 0 },
            'manutencao': { label: 'Em manutenção', cls: 'manut', gravidade: 1 },
            'parcial-manutencao': { label: 'Parcial · Em manutenção', cls: 'manut', gravidade: 1 },
            'danificado': { label: 'Danificado (indisponível)', cls: 'dano', gravidade: 2 },
            'indisponivel': { label: 'Danificado (indisponível)', cls: 'dano', gravidade: 2 },
            'parcial-danificado': { label: 'Parcial · Danificado', cls: 'dano', gravidade: 2 },
        };

        let maxGravidade = 0;
        const itensHtml = itens.map(function (it) {
            const estRaw = String(it.estado_devolucao || '').trim().toLowerCase();
            const info = estadosMap[estRaw] || {
                label: estRaw ? estRaw.replace(/[-_]+/g, ' ') : 'Sem registro de avaria',
                cls: estRaw ? 'manut' : 'neutro',
                gravidade: estRaw ? 1 : 0,
            };
            if (info.gravidade > maxGravidade) maxGravidade = info.gravidade;
            const qtd = it.qtd_aprovada != null ? it.qtd_aprovada : it.qtd_solicitada;
            return `
                <div class="info-finalizado-item">
                    <div>
                        <span class="info-finalizado-item-nome">${escapar(it.nome_comp || 'Componente')}</span>
                        <span class="info-finalizado-item-qtd">(${escapar(String(qtd || 1))} un.)</span>
                    </div>
                    <span class="devolucao-pill ${info.cls}">${escapar(info.label)}</span>
                </div>
            `;
        }).join('');

        if (maxGravidade >= 2) {
            btnEl.classList.add('tem-dano');
        } else if (maxGravidade === 1) {
            btnEl.classList.add('tem-ocorrencia');
        }

        let metaTxt = '';
        if (avaliacao && (avaliacao.nome_ator || avaliacao.criado_em)) {
            const partesMeta = [];
            if (avaliacao.nome_ator) partesMeta.push('Registrado por ' + avaliacao.nome_ator);
            if (avaliacao.criado_em) {
                const m = String(avaliacao.criado_em).match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
                if (m) {
                    partesMeta.push(m[4] && m[5] ? `${m[3]}/${m[2]}/${m[1]} às ${m[4]}:${m[5]}` : `${m[3]}/${m[2]}/${m[1]}`);
                }
            }
            metaTxt = partesMeta.join(' · ');
        }

        const descTxt = avaliacao && avaliacao.descricao
            ? avaliacao.descricao
            : (maxGravidade === 0
                ? 'Devolução finalizada sem registro de danos ou manutenção.'
                : 'Ocorrências registradas na devolução dos itens abaixo.');

        boxEl.innerHTML = `
            <div class="info-finalizado-head">
                <div>
                    <p class="info-finalizado-title">Avaliação da devolução</p>
                    ${metaTxt ? `<p class="info-finalizado-meta">${escapar(metaTxt)}</p>` : ''}
                </div>
                <button type="button" class="info-finalizado-close" aria-label="Fechar avaliação">×</button>
            </div>
            <p class="info-finalizado-note">${escapar(descTxt)}</p>
            ${itensHtml ? `<div class="info-finalizado-itens">${itensHtml}</div>` : ''}
        `;

        const fecharBox = function () {
            boxEl.hidden = true;
            btnEl.setAttribute('aria-expanded', 'false');
        };
        const closeBtn = boxEl.querySelector('.info-finalizado-close');
        if (closeBtn) closeBtn.addEventListener('click', fecharBox);

        btnEl.hidden = false;
        btnEl.onclick = function () {
            const abrir = boxEl.hidden;
            boxEl.hidden = !abrir;
            btnEl.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        };
    }

    global.CircuitoPedidoCalendario = {
        normalizarIso: normalizarIso,
        formatarBr: formatarBr,
        calcularPrazoDias: calcularPrazoDias,
        formatarPrazoDias: formatarPrazoDias,
        renderizarCalendarioPedido: renderizarCalendarioPedido,
        configurarInfoFinalizado: configurarInfoFinalizado,
    };
})(window);
