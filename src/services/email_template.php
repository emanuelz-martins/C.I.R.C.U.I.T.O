<?php
declare(strict_types=1);

/**
 * Templates HTML transacionais para e-mails de conta do C.I.R.C.U.I.T.O.
 * Usa layout em tabelas + CSS inline e imagens embutidas (CID) para máxima
 * compatibilidade com Gmail, Outlook, Apple Mail e dispositivos móveis.
 */

function emailRecursosVisuais(): array
{
    $dir = dirname(__DIR__, 2) . '/public/assets/img/sempre';
    return [
        'circuito-logo' => [
            'caminho' => $dir . '/email-logo.png',
            'nome' => 'circuito-logo.png',
            'tipo' => 'image/png',
        ],
        'circuito-simbolo' => [
            'caminho' => $dir . '/email-simbolo.png',
            'nome' => 'circuito-simbolo.png',
            'tipo' => 'image/png',
        ],
    ];
}

function emailEscaparHtml(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function emailPrimeiroNome(string $nome): string
{
    $nome = trim(preg_replace('/\s+/u', ' ', $nome) ?? '');
    if ($nome === '' || mb_strtolower($nome, 'UTF-8') === 'estudante sigaa') {
        return '';
    }
    $partes = explode(' ', $nome);
    $primeiro = trim($partes[0] ?? '');
    return mb_strlen($primeiro, 'UTF-8') > 40 ? mb_substr($primeiro, 0, 40, 'UTF-8') : $primeiro;
}

function emailHtmlBase(
    string $preheader,
    string $titulo,
    string $corpoHtml,
    string $rodapeAviso,
    string $corFaixaTopo = '#18181b',
    string $etiquetaRodape = 'E-mail automático de segurança'
): string
{
    $preheaderEsc = emailEscaparHtml($preheader);
    $tituloEsc = emailEscaparHtml($titulo);
    $rodapeAvisoEsc = emailEscaparHtml($rodapeAviso);
    $corFaixaEsc = preg_match('/^#[0-9a-fA-F]{6}$/', $corFaixaTopo) ? $corFaixaTopo : '#18181b';
    $etiquetaRodapeEsc = emailEscaparHtml($etiquetaRodape);
    $preencherPreheader = str_repeat('&#847;&zwnj;&nbsp;', 36);

    return <<<HTML
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{$tituloEsc}</title>
    <style>
        @media only screen and (max-width: 480px) {
            .email-outer { padding: 16px 10px !important; }
            .email-header { padding: 20px 18px 16px 18px !important; }
            .email-body { padding: 24px 20px 20px 20px !important; }
            .email-note { padding: 0 20px 22px 20px !important; }
            .email-code { font-size: 28px !important; letter-spacing: 6px !important; padding-left: 6px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#18181b;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#f4f4f5;">
        {$preheaderEsc}{$preencherPreheader}
    </div>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background-color:#f4f4f5;width:100%;table-layout:fixed;border-collapse:collapse;">
        <tr>
            <td class="email-outer" align="center" style="padding:32px 16px;">
                <div style="max-width:540px;width:100%;margin:0 auto;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:540px;width:100%;table-layout:fixed;background-color:#ffffff;border:1px solid #e4e4e7;border-radius:16px;border-collapse:separate;overflow:hidden;">
                    <tr>
                        <td style="background-color:{$corFaixaEsc};height:4px;font-size:0;line-height:0;border-top-left-radius:15px;border-top-right-radius:15px;">&nbsp;</td>
                    </tr>
                    <tr>
                        <td class="email-header" align="center" style="background-color:#ffffff;padding:24px 28px 20px 28px;border-bottom:1px solid #ececef;">
                            <img src="cid:circuito-logo" alt="C.I.R.C.U.I.T.O. (Controle Integrado de Registro e Catálogo Unificado de Itens Tecnológicos e Operacionais)" style="display:block;width:100%;max-width:450px;height:auto;margin:0 auto;border:0;outline:none;text-decoration:none;">
                        </td>
                    </tr>
                    <tr>
                        <td class="email-body" align="center" style="background-color:#ffffff;padding:32px 28px 24px 28px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 18px auto;border-collapse:separate;">
                                <tr>
                                    <td align="center" valign="middle" style="width:68px;height:58px;background-color:#18181b;border-radius:14px;text-align:center;vertical-align:middle;">
                                        <img src="cid:circuito-simbolo" alt="Símbolo C.I.R.C.U.I.T.O." width="44" height="33" style="display:block;width:44px;height:33px;margin:0 auto;border:0;outline:none;">
                                    </td>
                                </tr>
                            </table>
                            <h1 style="margin:0 0 12px 0;font-size:22px;line-height:1.3;font-weight:700;color:#111827;letter-spacing:-0.02em;text-align:center;">
                                {$tituloEsc}
                            </h1>
                            {$corpoHtml}
                        </td>
                    </tr>
                    <tr>
                        <td class="email-note" style="background-color:#ffffff;padding:0 28px 28px 28px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid #ececef;border-collapse:collapse;">
                                <tr>
                                    <td style="padding-top:18px;font-size:13px;line-height:1.6;color:#71717a;text-align:center;">
                                        {$rodapeAvisoEsc}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="background-color:#fafafa;border-top:1px solid #ececef;padding:16px 24px;border-bottom-left-radius:15px;border-bottom-right-radius:15px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto;border-collapse:collapse;">
                                <tr>
                                    <td valign="middle" style="padding-right:8px;">
                                        <img src="cid:circuito-simbolo" alt="" width="20" height="15" style="display:block;width:20px;height:15px;border:0;outline:none;">
                                    </td>
                                    <td valign="middle" style="font-size:12px;line-height:1.4;color:#71717a;">
                                        <strong style="color:#3f3f46;font-weight:600;">C.I.R.C.U.I.T.O.</strong> &middot; {$etiquetaRodapeEsc}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
                </div>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
}

function emailHtmlCodigoConfirmacao(string $codigo, string $nome = ''): string
{
    $codigoEsc = emailEscaparHtml($codigo);
    $primeiroNome = emailPrimeiroNome($nome);
    $saudacao = $primeiroNome !== ''
        ? 'Olá, <strong>' . emailEscaparHtml($primeiroNome) . '</strong>! Use o código abaixo para confirmar seu e-mail na sua conta do C.I.R.C.U.I.T.O.:'
        : 'Olá! Use o código abaixo para confirmar seu e-mail na sua conta do C.I.R.C.U.I.T.O.:';

    $corpo = <<<HTML
<p style="margin:0 0 24px 0;font-size:15px;line-height:1.6;color:#3f3f46;text-align:center;">
    {$saudacao}
</p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 auto 18px auto;border-collapse:separate;">
    <tr>
        <td align="center" style="background-color:#f4f4f5;border:1px solid #d4d4d8;border-radius:12px;padding:22px 20px;">
            <div style="font-size:11px;line-height:1.2;font-weight:600;letter-spacing:0.12em;text-transform:uppercase;color:#71717a;margin-bottom:10px;">
                Código de confirmação
            </div>
            <div class="email-code" style="font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,Courier,monospace;font-size:32px;line-height:1.2;font-weight:700;letter-spacing:8px;padding-left:8px;color:#111827;white-space:nowrap;">
                {$codigoEsc}
            </div>
        </td>
    </tr>
</table>
<p style="margin:0;font-size:13px;line-height:1.5;color:#52525b;text-align:center;">
    Este código vale por até <strong style="color:#18181b;">10 minutos</strong> e pode ser usado uma única vez.
</p>
HTML;

    return emailHtmlBase(
        "Seu código de confirmação do C.I.R.C.U.I.T.O. é $codigo (válido por 10 minutos).",
        'Confirme seu e-mail',
        $corpo,
        'Não compartilhe este código com ninguém. Se você não solicitou esta confirmação, pode ignorar esta mensagem com segurança.'
    );
}

function emailHtmlEmailAlterado(string $nome = ''): string
{
    $primeiroNome = emailPrimeiroNome($nome);
    $saudacao = $primeiroNome !== ''
        ? 'Olá, <strong>' . emailEscaparHtml($primeiroNome) . '</strong>. O endereço de e-mail vinculado à sua conta foi alterado após confirmação da sua identidade e do novo endereço.'
        : 'O endereço de e-mail vinculado à sua conta foi alterado após confirmação da sua identidade e do novo endereço.';

    $corpo = <<<HTML
<p style="margin:0 0 20px 0;font-size:15px;line-height:1.6;color:#3f3f46;text-align:center;">
    {$saudacao}
</p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 auto;border-collapse:separate;">
    <tr>
        <td style="background-color:#f4f4f5;border:1px solid #d4d4d8;border-radius:12px;padding:16px 20px;font-size:14px;line-height:1.6;color:#27272a;text-align:center;">
            Seu login institucional continua o mesmo. Caso não reconheça essa alteração, procure a equipe do laboratório imediatamente.
        </td>
    </tr>
</table>
HTML;

    return emailHtmlBase(
        'O endereço de e-mail da sua conta no C.I.R.C.U.I.T.O. foi alterado.',
        'E-mail da conta alterado',
        $corpo,
        'Este aviso foi enviado ao endereço anterior por segurança para manter você informado sobre mudanças na sua conta.'
    );
}

function emailAssuntoPedidoAtrasado(string $numeroPedido): string
{
    $num = ltrim(trim($numeroPedido), '#');
    if ($num === '') {
        return 'C.I.R.C.U.I.T.O.: Aviso de devolução em atraso';
    }
    return "C.I.R.C.U.I.T.O.: Aviso de devolução em atraso (Pedido #{$num})";
}

function emailTextoPedidoAtrasado(array $dados): string
{
    $nome = trim((string) ($dados['nome'] ?? ''));
    $primeiro = emailPrimeiroNome($nome);
    $saudacao = $primeiro !== '' ? "Olá, {$primeiro}," : 'Olá,';
    $numero = ltrim(trim((string) ($dados['numero_pedido'] ?? '')), '#');
    $refPedido = $numero !== '' ? "Pedido #{$numero}" : 'seu pedido';
    $dataDev = trim((string) ($dados['data_devolucao'] ?? ''));
    $dias = max(0, (int) ($dados['dias_atraso'] ?? 0));
    $tempoTexto = $dias > 0
        ? ($dias === 1 ? '1 dia de atraso' : "{$dias} dias de atraso")
        : 'prazo vencido';

    $linhas = [
        $saudacao,
        '',
        "Identificamos que a devolução dos materiais vinculados ao {$refPedido}, do Laboratório de Hardware (IFFar · Campus Frederico Westphalen), encontra-se em atraso ({$tempoTexto}).",
    ];
    if ($dataDev !== '' && mb_strtolower($dataDev, 'UTF-8') !== 'não informada') {
        $linhas[] = "Data prevista de devolução: {$dataDev}.";
    }

    $itens = is_array($dados['itens'] ?? null) ? $dados['itens'] : [];
    if ($itens !== []) {
        $linhas[] = '';
        $linhas[] = 'Materiais pendentes de devolução:';
        foreach ($itens as $item) {
            $nomeItem = trim((string) ($item['nome'] ?? 'Componente'));
            $qtdItem = max(1, (int) ($item['qtd'] ?? 1));
            $linhas[] = "- {$nomeItem} ({$qtdItem} un.)";
        }
    }

    $linhas[] = '';
    $linhas[] = 'BLOQUEIO TEMPORÁRIO DA CONTA';
    $linhas[] = 'Por conta deste atraso, sua conta no sistema C.I.R.C.U.I.T.O. foi bloqueada automaticamente para a realização de novos pedidos. O desbloqueio acontecerá automaticamente somente após a devolução e a conferência dos materiais no laboratório.';
    $linhas[] = '';
    $linhas[] = 'Solicitamos que compareça ao Laboratório de Hardware o mais breve possível para regularizar a entrega. Caso já tenha efetuado a devolução ou necessite de orientações, procure a equipe do laboratório.';
    $linhas[] = '';
    $linhas[] = 'Atenciosamente,';
    $linhas[] = 'Equipe do Laboratório de Hardware · C.I.R.C.U.I.T.O.';

    return implode("\n", $linhas);
}

function emailHtmlPedidoAtrasado(array $dados): string
{
    $nome = trim((string) ($dados['nome'] ?? ''));
    $primeiro = emailPrimeiroNome($nome);
    $numero = ltrim(trim((string) ($dados['numero_pedido'] ?? '')), '#');
    $refPedido = $numero !== '' ? "Pedido #{$numero}" : 'empréstimo ativo';
    $refPedidoEsc = emailEscaparHtml($refPedido);
    $codigoPedidoEsc = emailEscaparHtml($numero !== '' ? "#{$numero}" : 'Ativo');
    $dataDev = trim((string) ($dados['data_devolucao'] ?? ''));
    $dataDevExib = ($dataDev !== '' && mb_strtolower($dataDev, 'UTF-8') !== 'não informada') ? $dataDev : 'Prazo expirado';
    $dataDevEsc = emailEscaparHtml($dataDevExib);
    $dias = max(0, (int) ($dados['dias_atraso'] ?? 0));
    $tempoTexto = $dias > 0
        ? ($dias === 1 ? '1 dia' : "{$dias} dias")
        : 'Prazo vencido';
    $tempoEsc = emailEscaparHtml($tempoTexto);

    $saudacaoHtml = $primeiro !== ''
        ? 'Olá, <strong style="color:#111827;">' . emailEscaparHtml($primeiro) . '</strong>,'
        : 'Olá,';

    $itens = is_array($dados['itens'] ?? null) ? $dados['itens'] : [];
    $itensLinhaHtml = '';
    if ($itens !== []) {
        $itensLista = [];
        foreach ($itens as $item) {
            $nomeItemEsc = emailEscaparHtml(trim((string) ($item['nome'] ?? 'Componente')));
            $qtdItem = max(1, (int) ($item['qtd'] ?? 1));
            $itensLista[] = "<div style=\"padding:3px 0;font-size:13px;line-height:1.45;color:#27272a;\">&bull; {$nomeItemEsc} <strong style=\"color:#111827;\">({$qtdItem} un.)</strong></div>";
        }
        $itensBloco = implode('', $itensLista);
        $itensLinhaHtml = <<<HTML
    <tr>
        <td colspan="2" style="padding:12px 16px 14px 16px;border-top:1px solid #e4e4e7;">
            <div style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#71717a;margin-bottom:6px;">
                Materiais vinculados
            </div>
            {$itensBloco}
        </td>
    </tr>
HTML;
    }

    $corpo = <<<HTML
<div style="margin:0 auto 14px auto;text-align:center;">
    <span style="display:inline-block;padding:5px 12px;border-radius:999px;background-color:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;">
        Devolução em atraso &middot; Conta bloqueada
    </span>
</div>
<p style="margin:0 0 18px 0;font-size:15px;line-height:1.65;color:#3f3f46;text-align:left;">
    {$saudacaoHtml}<br><br>
    Informamos que o prazo previsto para devolução dos materiais do <strong style="color:#111827;">{$refPedidoEsc}</strong> no Laboratório de Hardware (IFFar &middot; Campus Frederico Westphalen) foi ultrapassado.
</p>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 auto 18px auto;background-color:#fafafa;border:1px solid #e4e4e7;border-radius:12px;border-collapse:separate;overflow:hidden;text-align:left;">
    <tr>
        <td width="50%" style="padding:12px 16px;border-bottom:1px solid #e4e4e7;border-right:1px solid #e4e4e7;vertical-align:top;">
            <div style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#71717a;margin-bottom:4px;">Pedido</div>
            <div style="font-size:14px;font-weight:700;color:#111827;">{$codigoPedidoEsc}</div>
        </td>
        <td width="50%" style="padding:12px 16px;border-bottom:1px solid #e4e4e7;vertical-align:top;">
            <div style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#71717a;margin-bottom:4px;">Devolução prevista</div>
            <div style="font-size:14px;font-weight:700;color:#111827;">{$dataDevEsc}</div>
        </td>
    </tr>
    <tr>
        <td width="50%" style="padding:12px 16px;border-right:1px solid #e4e4e7;vertical-align:top;">
            <div style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#71717a;margin-bottom:4px;">Tempo em atraso</div>
            <div style="font-size:14px;font-weight:700;color:#b91c1c;">{$tempoEsc}</div>
        </td>
        <td width="50%" style="padding:12px 16px;vertical-align:top;">
            <div style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#71717a;margin-bottom:4px;">Situação da conta</div>
            <div style="font-size:13px;font-weight:700;color:#b91c1c;">Bloqueada p/ novos pedidos</div>
        </td>
    </tr>
    {$itensLinhaHtml}
</table>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 auto 20px auto;background-color:#fef2f2;border:1px solid #fecaca;border-left:4px solid #dc2626;border-radius:10px;border-collapse:separate;text-align:left;">
    <tr>
        <td style="padding:15px 18px;">
            <div style="font-size:13px;font-weight:700;color:#991b1b;margin-bottom:6px;">
                Bloqueio automático ativo até a devolução
            </div>
            <div style="font-size:13px;line-height:1.6;color:#7f1d1d;">
                Enquanto este empréstimo permanecer pendente, sua conta no <strong style="color:#7f1d1d;">C.I.R.C.U.I.T.O.</strong> permanecerá bloqueada para novas solicitações. <strong style="color:#7f1d1d;">O desbloqueio será realizado automaticamente assim que os materiais forem devolvidos e conferidos no laboratório.</strong>
            </div>
        </td>
    </tr>
</table>
<p style="margin:0;font-size:14px;line-height:1.65;color:#52525b;text-align:left;">
    Solicitamos que compareça ao Laboratório de Hardware o mais breve possível para regularizar a devolução. Caso já tenha entregue os componentes ou enfrente alguma dificuldade, procure a equipe do laboratório para orientações.
</p>
HTML;

    return emailHtmlBase(
        "Aviso de atraso no {$refPedido}: sua conta no C.I.R.C.U.I.T.O. está bloqueada até a devolução dos materiais.",
        'Devolução de empréstimo em atraso',
        $corpo,
        'Este é um comunicado automático gerado pelo sistema C.I.R.C.U.I.T.O. Assim que a devolução for confirmada no laboratório, sua conta será desbloqueada automaticamente.',
        '#dc2626',
        'Comunicado automático de empréstimo'
    );
}
