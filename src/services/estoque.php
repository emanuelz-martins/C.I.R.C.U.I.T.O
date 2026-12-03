<?php
declare(strict_types=1);

function estoqueSaldoEmprestavel(int $aptas, int $minimo): int
{
    return max(0, $aptas - max(0, $minimo));
}

function estoqueSituacao(int $aptas, int $minimo): string
{
    return estoqueSaldoEmprestavel($aptas, $minimo) > 0 ? 'disponivel' : 'indisponivel';
}

function estoqueEmprestavel(array $componente): int
{
    return ($componente['status_atual'] ?? 'disponivel') === 'disponivel'
        ? estoqueSaldoEmprestavel((int) $componente['qtd_disponivel'], (int) ($componente['nivel_minimo'] ?? 0)) : 0;
}

/** Identifica o saldo exibido ao abrir a edição para proteger reservas e devoluções posteriores. */
function estoqueVersaoEdicao(array $componente): string
{
    return hash('sha256', implode(':', [
        (int) $componente['id_comp'],
        (int) $componente['qtd_disponivel'],
        (int) ($componente['qtd_manutencao'] ?? 0),
        (int) ($componente['qtd_indisponivel'] ?? 0),
        (int) $componente['qtd_max_user'],
        (int) ($componente['nivel_minimo'] ?? 0),
        (string) $componente['status_atual'],
    ]));
}
