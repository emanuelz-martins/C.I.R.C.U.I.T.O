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

function emailHtmlBase(string $preheader, string $titulo, string $corpoHtml, string $rodapeAviso): string
{
    $preheaderEsc = emailEscaparHtml($preheader);
    $tituloEsc = emailEscaparHtml($titulo);
    $rodapeAvisoEsc = emailEscaparHtml($rodapeAviso);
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
                        <td style="background-color:#18181b;height:4px;font-size:0;line-height:0;border-top-left-radius:15px;border-top-right-radius:15px;">&nbsp;</td>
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
                                        <strong style="color:#3f3f46;font-weight:600;">C.I.R.C.U.I.T.O.</strong> &middot; E-mail automático de segurança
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
