<?php
declare(strict_types=1);

function carrinhoDemonstracaoAtiva(): bool
{
    return ($_SESSION['auth_user']['perfil'] ?? null) === 'admin'
        && ($_SESSION['admin_visualizacao'] ?? null) === 'estudante';
}

function carrinhoNavegador(): string
{
    $chave = $_COOKIE['circuito_carrinho'] ?? '';
    if (!is_string($chave) || !preg_match('/^[a-f0-9]{64}$/D', $chave)) {
        $chave = bin2hex(random_bytes(32));
        $caminho = rtrim((string) parse_url((string) env('APP_URL', '/'), PHP_URL_PATH), '/');
        setcookie('circuito_carrinho', $chave, [
            'expires' => time() + 60 * 60 * 24 * 365,
            'path' => $caminho . '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return hash('sha256', $chave);
}

/** Serializa as escritas do carrinho e o envio de pedidos de uma mesma conta. */
function carrinhoBloquearConta(PDO $pdo, int $usuario): void
{
    $stmt = $pdo->prepare('SELECT id_user FROM Usuario WHERE id_user = ? FOR UPDATE');
    $stmt->execute([$usuario]);
    if ($stmt->fetchColumn() === false) {
        throw new RuntimeException('Conta indisponível.');
    }
}

function carrinhoMigrarSessao(PDO $pdo, int $usuario, string $navegador): void
{
    if (empty($_SESSION['carrinho'])) {
        return;
    }
    $pdo->beginTransaction();
    try {
        carrinhoBloquearConta($pdo, $usuario);
        $stmt = $pdo->prepare('INSERT INTO Carrinho_Item (id_user, navegador, id_comp, quantidade)
            SELECT ?, ?, id_comp, ? FROM Componente WHERE id_comp = ?
            ON DUPLICATE KEY UPDATE quantidade = Carrinho_Item.quantidade');
        foreach ($_SESSION['carrinho'] as $item) {
            $quantidade = (int) ($item['quantidade'] ?? 0);
            if ($quantidade > 0) {
                $stmt->execute([$usuario, $navegador, $quantidade, (int) ($item['id'] ?? 0)]);
            }
        }
        $pdo->commit();
        unset($_SESSION['carrinho']);
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}

function carrinhoQuantidades(PDO $pdo, int $usuario, string $navegador): array
{
    $stmt = $pdo->prepare('SELECT id_comp, quantidade FROM Carrinho_Item WHERE id_user = ? AND navegador = ? ORDER BY id_comp');
    $stmt->execute([$usuario, $navegador]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}
