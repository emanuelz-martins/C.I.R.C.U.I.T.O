<?php
declare(strict_types=1);

/**
 * Helpers para manter URLs de imagens (componentes e fotos de perfil)
 * portáveis entre subcaminhos locais (ex.: /C.I.R.C.U.I.T.O/public) e raiz (Alwaysdata).
 */

function appBasePath(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $basePath = '';
    if (function_exists('env')) {
        $basePath = rtrim((string) parse_url((string) env('APP_URL', ''), PHP_URL_PATH), '/');
    }
    if ($basePath === '' && isset($_SERVER['SCRIPT_NAME'])) {
        $scriptPath = str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']);
        if (preg_match('#^(.*?/public)(?:/|$)#', $scriptPath, $m)) {
            $basePath = rtrim($m[1], '/');
        }
    }

    $cached = $basePath;
    return $cached;
}

/**
 * Normaliza o caminho salvo no banco para formato independente de subpasta:
 * - Mantém URLs externas (https://... do Google etc.)
 * - Remove qualquer prefixo como /C.I.R.C.U.I.T.O/public antes de /assets/img/
 */
function normalizarUrlImagemArmazenamento(?string $url): ?string
{
    $url = trim((string) ($url ?? ''));
    if ($url === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    if (preg_match('#(?:^|/)(assets/img/.+)$#', $url, $m)) {
        return '/' . ltrim($m[1], '/');
    }
    return $url;
}

/**
 * Resolve uma URL de imagem vinda do banco para o ambiente atual (XAMPP ou Alwaysdata).
 */
function resolverUrlImagem(?string $url): string
{
    $url = trim((string) ($url ?? ''));
    if ($url === '') {
        return '';
    }
    if (preg_match('#^(?:https?://|data:image/)#i', $url)) {
        return $url;
    }
    if (preg_match('#(?:^|/)(assets/img/.+)$#', $url, $m)) {
        $rel = ltrim($m[1], '/');
        $relSemQuery = (string) strtok($rel, '?#');
        $arquivoFisico = dirname(__DIR__, 2) . '/public/' . $relSemQuery;
        if (!is_file($arquivoFisico)) {
            return '';
        }
        $base = appBasePath();
        return ($base !== '' ? $base : '') . '/' . $rel;
    }
    return $url;
}
