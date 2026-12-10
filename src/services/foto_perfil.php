<?php
declare(strict_types=1);

const DIRETORIO_FOTOS_PERFIL = __DIR__ . '/../../public/assets/img/perfil/';
const LIMITE_FOTO_PERFIL = 5 * 1024 * 1024;
const FORMATOS_FOTO_PERFIL = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/gif' => 'gif',
];

function fotoPerfilUpload(mixed $arquivo): ?array
{
    if ($arquivo === null || (is_array($arquivo) && ($arquivo['error'] ?? null) === UPLOAD_ERR_NO_FILE)) {
        return null;
    }
    if (!is_array($arquivo)) {
        throw new DomainException('Envie uma imagem válida.');
    }
    $codigo = $arquivo['error'] ?? null;
    if ($codigo !== UPLOAD_ERR_OK) {
        throw new DomainException(match ($codigo) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'A imagem deve ter no máximo 5 MB.',
            UPLOAD_ERR_PARTIAL => 'O envio ficou incompleto. Tente novamente.',
            default => 'Não foi possível receber a imagem.',
        });
    }
    $temporario = $arquivo['tmp_name'] ?? null;
    if (!is_string($temporario) || !is_uploaded_file($temporario)) {
        throw new DomainException('Envie uma imagem válida.');
    }
    if (($arquivo['size'] ?? 0) > LIMITE_FOTO_PERFIL) {
        throw new DomainException('A imagem deve ter no máximo 5 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporario);
    $dimensoes = @getimagesize($temporario);
    if (!isset(FORMATOS_FOTO_PERFIL[$mime]) || !$dimensoes || $dimensoes['mime'] !== $mime || $dimensoes[0] <= 0 || $dimensoes[1] <= 0) {
        throw new DomainException('Formato inválido. Use JPG, PNG, WEBP ou GIF.');
    }
    if ($dimensoes[0] !== $dimensoes[1]) {
        throw new DomainException('Recorte a foto em um quadrado antes de salvar.');
    }
    return ['temporario' => $temporario, 'extensao' => FORMATOS_FOTO_PERFIL[$mime]];
}

function nomeArquivoFotoPerfil(mixed $url, int $usuario): ?string
{
    if (!is_string($url) || $url === '') {
        return null;
    }
    $partes = parse_url($url);
    if (!is_array($partes) || isset($partes['scheme']) || isset($partes['host'])
        || !preg_match("~(?:^|/)assets/img/perfil/(user_{$usuario}_[0-9a-f]{16}\.(?:jpg|png|webp|gif))\z~", $partes['path'] ?? '', $partesArquivo)) {
        return null;
    }
    return $partesArquivo[1];
}

function removerFotoPerfilAnterior(mixed $url, int $usuario): void
{
    // Só remove arquivos de upload que foram criados para esta conta.
    $nome = nomeArquivoFotoPerfil($url, $usuario);
    if ($nome === null) {
        return;
    }
    $arquivo = DIRETORIO_FOTOS_PERFIL . $nome;
    if (is_file($arquivo) && !@unlink($arquivo)) {
        error_log('Falha ao remover uma foto de perfil anterior.');
    }
}

/** Atualiza apenas campos já validados pelas rotas de perfil pessoal e edição administrativa. */
function atualizarPerfilComFoto(PDO $pdo, int $usuario, array $campos, array $params, ?array $foto): ?string
{
    $atualizar = static function (array $atribuicoes, array $valores) use ($pdo, $usuario): void {
        if ($atribuicoes) {
            $pdo->prepare('UPDATE Usuario SET ' . implode(', ', $atribuicoes) . ' WHERE id_user = :id AND removido_em IS NULL')
                ->execute(['id' => $usuario] + $valores);
        }
    };
    if ($foto === null) {
        $atualizar($campos, $params);
        return null;
    }

    if (!is_dir(DIRETORIO_FOTOS_PERFIL) && !@mkdir(DIRETORIO_FOTOS_PERFIL, 0755, true) && !is_dir(DIRETORIO_FOTOS_PERFIL)) {
        throw new RuntimeException('Não foi possível preparar o diretório de fotos.');
    }
    $nome = 'user_' . $usuario . '_' . bin2hex(random_bytes(8)) . '.' . $foto['extensao'];
    $destino = DIRETORIO_FOTOS_PERFIL . $nome;
    // Armazena caminho independente de subpasta (/assets/img/perfil/...) para portabilidade XAMPP <-> Alwaysdata.
    $url = '/assets/img/perfil/' . $nome;
    $movida = false;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT foto_perfil FROM Usuario WHERE id_user = ? AND removido_em IS NULL FOR UPDATE');
        $stmt->execute([$usuario]);
        $antiga = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($antiga === false) {
            throw new DomainException('Usuário não encontrado.');
        }
        $movida = @move_uploaded_file($foto['temporario'], $destino);
        if (!$movida) {
            throw new RuntimeException('Não foi possível salvar a imagem.');
        }
        $campos[] = 'foto_perfil = :foto_perfil';
        $params['foto_perfil'] = $url;
        $atualizar($campos, $params);
        $pdo->commit();
    } catch (Throwable $erro) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
            if ($movida && !@unlink($destino)) {
                error_log('Falha ao remover uma foto de perfil de um envio desfeito.');
            }
        }
        throw $erro;
    }
    removerFotoPerfilAnterior($antiga['foto_perfil'], $usuario);
    return $url;
}
