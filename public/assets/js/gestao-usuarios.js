function reordenarUsuariosPorSituacao() {
    const lista = document.querySelector('.user-list');
    if (!lista) return;
    const compararNomes = new Intl.Collator('pt-BR', { sensitivity: 'base' });
    const situacao = card => card.classList.contains('bloqueado') ? 2
        : (card.classList.contains('prebloqueado') ? 1 : 0);
    const nome = card => card.querySelector('.user-nome').textContent.trim();
    const cards = Array.from(lista.querySelectorAll('.user-card'));
    cards.sort((a, b) => situacao(a) - situacao(b) || compararNomes.compare(nome(a), nome(b))
        || Number(a.dataset.userId) - Number(b.dataset.userId));
    cards.forEach(card => lista.appendChild(card));
}
