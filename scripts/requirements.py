#!/usr/bin/env python3
"""
Preparador de ambiente local do C.I.R.C.U.I.T.O. (exclusivo da branch local).

Verifica PHP 8.0+ e extensões, detecta MySQL (3306/3307), gera o .env local,
cria o banco e importa src/database/seeds/schema.sql de forma idempotente,
cria contas de demonstração se o banco estiver vazio e inicia o servidor local.
"""
from __future__ import annotations

import argparse
import getpass
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import sys

ROOT = Path(__file__).resolve().parent.parent
SCHEMA_PATH = ROOT / "src" / "database" / "seeds" / "schema.sql"
ENV_EXAMPLE_PATH = ROOT / ".env.example"
ENV_PATH = ROOT / ".env"
PUBLIC_DIR = ROOT / "public"

EXTENSOES_OBRIGATORIAS = ("pdo_mysql", "mbstring", "fileinfo", "openssl", "json")


def info(msg: str) -> None:
    print(f"[OK] {msg}")


def aviso(msg: str) -> None:
    print(f"[!] {msg}")


def erro(msg: str) -> None:
    print(f"[ERRO] {msg}", file=sys.stderr)


def localizar_php() -> str | None:
    encontrado = shutil.which("php")
    if encontrado:
        return encontrado
    candidatos = [
        Path(r"C:\xampp\php\php.exe"),
        Path("/opt/lampp/bin/php"),
        Path("/usr/bin/php"),
        Path("/usr/local/bin/php"),
        Path("/opt/homebrew/bin/php"),
    ]
    for caminho in candidatos:
        if caminho.is_file():
            return str(caminho)
    return None


def verificar_php(php_bin: str) -> dict:
    codigo = (
        "echo json_encode(["
        "'version' => PHP_VERSION,"
        "'major' => PHP_MAJOR_VERSION,"
        "'minor' => PHP_MINOR_VERSION,"
        "'ext' => array_values(array_filter("
        + json.dumps(list(EXTENSOES_OBRIGATORIAS))
        + ", static fn($e) => !extension_loaded($e)))"
        "]);"
    )
    proc = subprocess.run([php_bin, "-r", codigo], capture_output=True, text=True, check=False)
    if proc.returncode != 0:
        raise RuntimeError(f"Falha ao executar PHP ({php_bin}): {proc.stderr.strip()}")
    dados = json.loads(proc.stdout.strip())
    if int(dados["major"]) < 8:
        raise RuntimeError(f"PHP 8.0+ obrigatório; encontrado PHP {dados['version']}.")
    if dados["ext"]:
        raise RuntimeError(f"Extensões PHP ausentes: {', '.join(dados['ext'])}.")
    return dados


def porta_aberta(host: str, porta: int, timeout: float = 0.7) -> bool:
    try:
        with socket.create_connection((host, porta), timeout=timeout):
            return True
    except OSError:
        return False


def ler_env(caminho: Path) -> dict[str, str]:
    valores: dict[str, str] = {}
    if not caminho.is_file():
        return valores
    for linha in caminho.read_text(encoding="utf-8", errors="replace").splitlines():
        linha = linha.strip()
        if not linha or linha.startswith("#") or "=" not in linha:
            continue
        chave, valor = linha.split("=", 1)
        valores[chave.strip()] = valor.strip().strip('"').strip("'")
    return valores


def detectar_porta_mysql(host: str, preferida: int | None) -> int | None:
    candidatas: list[int] = []
    if preferida:
        candidatas.append(preferida)
    for p in (3306, 3307):
        if p not in candidatas:
            candidatas.append(p)
    for porta in candidatas:
        if porta_aberta(host, porta):
            return porta
    return None


def executar_php_banco(php_bin: str, script_php: str, env_extra: dict[str, str]) -> dict:
    env = os.environ.copy()
    env.update(env_extra)
    proc = subprocess.run(
        [php_bin],
        input=script_php,
        capture_output=True,
        text=True,
        encoding="utf-8",
        env=env,
        check=False,
    )
    if proc.returncode != 0:
        detalhe = (proc.stderr or proc.stdout).strip()
        raise RuntimeError(detalhe or f"Erro PHP código {proc.returncode}")
    return json.loads(proc.stdout.strip())


def testar_conexao_mysql(php_bin: str, host: str, porta: int, usuario: str, senha: str) -> bool:
    script = r"""<?php
try {
    $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', getenv('CFG_HOST'), (int) getenv('CFG_PORT'));
    new PDO($dsn, (string) getenv('CFG_USER'), (string) getenv('CFG_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'erro' => $e->getMessage()]);
}
"""
    res = executar_php_banco(
        php_bin,
        script,
        {"CFG_HOST": host, "CFG_PORT": str(porta), "CFG_USER": usuario, "CFG_PASS": senha},
    )
    return bool(res.get("ok"))


def preparar_banco_e_schema(
    php_bin: str, host: str, porta: int, usuario: str, senha: str, banco: str, seed_demo: bool
) -> dict:
    script = r"""<?php
declare(strict_types=1);
$host = (string) getenv('CFG_HOST');
$port = (int) getenv('CFG_PORT');
$user = (string) getenv('CFG_USER');
$pass = (string) getenv('CFG_PASS');
$dbName = (string) getenv('CFG_DB');
$schemaPath = (string) getenv('CFG_SCHEMA');
$seedDemo = getenv('CFG_SEED') === '1';

if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
    throw new RuntimeException('Nome do banco inválido.');
}

$opts = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_TIMEOUT => 10,
];
$pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, $opts);
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$dbName}`");

$sql = file_get_contents($schemaPath);
if ($sql === false) {
    throw new RuntimeException('Não foi possível ler schema.sql.');
}
$sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
$comandos = 0;
foreach (preg_split('/;[\t ]*(?:\r?\n|\z)/', $sql) as $cmd) {
    $limpo = trim($cmd);
    if ($limpo === '') continue;
    $linhasUteis = array_filter(
        preg_split('/\r?\n/', $limpo),
        static fn(string $l): bool => trim($l) !== '' && !str_starts_with(trim($l), '--')
    );
    if (!$linhasUteis) continue;
    $stmt = $pdo->query($limpo);
    if ($stmt !== false) {
        $stmt->closeCursor();
    }
    $comandos++;
}

$tabelas = count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
$demoCriadas = false;
if ($seedDemo && (int) $pdo->query('SELECT COUNT(*) FROM Usuario')->fetchColumn() === 0) {
    $hash = password_hash('123456', PASSWORD_DEFAULT);
    $insU = $pdo->prepare(
        'INSERT INTO Usuario (nome, login, hash_senha, tipo_perfil, email, email_verificado_em, nome_confirmado_em, forma_login)
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), "teste")'
    );
    $insU->execute(['Administrador Local', 'admin', $hash, 'admin', 'admin@local.invalid']);
    $insU->execute(['Laboratorista Local', 'laboratorista', $hash, 'laboratorista', 'lab@local.invalid']);
    $insU->execute(['Estudante Local', 'estudante', $hash, 'estudante', 'estudante@local.invalid']);

    if ((int) $pdo->query('SELECT COUNT(*) FROM Categoria')->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO Categoria (nome) VALUES (?)')->execute(['Arduinos']);
        $catArd = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO Categoria (nome) VALUES (?)')->execute(['Ferramentas']);
        $catFer = (int) $pdo->lastInsertId();

        $insC = $pdo->prepare(
            "INSERT INTO Componente (id_cat, nome, descricao, qtd_disponivel, qtd_max_user, status_atual)
             VALUES (?, ?, ?, ?, ?, 'disponivel')"
        );
        $insC->execute([$catArd, 'Placa Uno R3 + Cabo USB', "Placa compatível com Arduino Uno R3.\nIdeal para prototipagem no laboratório.", 10, 2]);
        $insC->execute([$catFer, 'Multímetro Digital', "Medição de tensão, corrente e resistência.\nAcompanha pontas de prova.", 5, 1]);
    }
    $demoCriadas = true;
}

echo json_encode([
    'ok' => true,
    'comandos' => $comandos,
    'tabelas' => $tabelas,
    'demo_criadas' => $demoCriadas,
]);
"""
    return executar_php_banco(
        php_bin,
        script,
        {
            "CFG_HOST": host,
            "CFG_PORT": str(porta),
            "CFG_USER": usuario,
            "CFG_PASS": senha,
            "CFG_DB": banco,
            "CFG_SCHEMA": str(SCHEMA_PATH),
            "CFG_SEED": "1" if seed_demo else "0",
        },
    )


def gerar_env_local(host: str, porta: int, banco: str, usuario: str, senha: str, app_url: str) -> None:
    exemplo = ler_env(ENV_EXAMPLE_PATH)
    google_id = exemplo.get("GOOGLE_CLIENT_ID", "")
    iffar_url = exemplo.get("IFFAR_AUTH_URL", "https://www3.fw.iffarroupilha.edu.br/auth/index.php")
    chave_email = secrets.token_hex(32)

    conteudo = "\n".join(
        [
            "# Gerado automaticamente por scripts/requirements.py (branch local)",
            "APP_ENV=local",
            "APP_DEBUG=true",
            f"APP_URL={app_url}",
            "",
            f"GOOGLE_CLIENT_ID={google_id}",
            "",
            "DB_CONNECTION=mysql",
            "DB_PROFILE=xampp",
            f"DB_HOST={host}",
            f"DB_PORT={porta}",
            f"DB_DATABASE={banco}",
            f"DB_USERNAME={usuario}",
            f"DB_PASSWORD={senha}",
            "",
            f"IFFAR_AUTH_URL={iffar_url}",
            "",
            "MAIL_TRANSPORT=local",
            "MAIL_FROM_ADDRESS=local@circuito.invalid",
            "MAIL_FROM_NAME=C.I.R.C.U.I.T.O.",
            f"EMAIL_VERIFICATION_KEY={chave_email}",
            "",
        ]
    )
    ENV_PATH.write_text(conteudo, encoding="utf-8")


def garantir_pastas_upload() -> None:
    for rel in ("public/assets/img/componentes", "public/assets/img/perfil"):
        (ROOT / rel).mkdir(parents=True, exist_ok=True)


def main() -> int:
    parser = argparse.ArgumentParser(description="Configura e inicia o C.I.R.C.U.I.T.O. localmente.")
    parser.add_argument("--host", default=None, help="Host do MySQL (padrão: 127.0.0.1)")
    parser.add_argument("--port", type=int, default=None, help="Porta do MySQL (auto-detecta 3306/3307)")
    parser.add_argument("--user", default=None, help="Usuário do MySQL (padrão: root)")
    parser.add_argument("--password", default=None, help="Senha do MySQL (padrão: vazia)")
    parser.add_argument("--db", default=None, help="Nome do banco de dados (padrão: circuito)")
    parser.add_argument("--serve-port", type=int, default=8000, help="Porta HTTP do servidor PHP local (padrão: 8000)")
    parser.add_argument("--force-env", action="store_true", help="Sobrescreve o arquivo .env existente")
    parser.add_argument("--no-serve", action="store_true", help="Apenas prepara o ambiente sem iniciar o servidor")
    parser.add_argument("--check", action="store_true", help="Somente valida requisitos sem alterar .env ou iniciar servidor")
    args = parser.parse_args()

    print("=== C.I.R.C.U.I.T.O. — Setup Local ===")

    php_bin = localizar_php()
    if not php_bin:
        erro("PHP 8.0+ não encontrado. Instale o XAMPP (https://www.apachefriends.org/) ou PHP CLI e tente novamente.")
        return 1

    try:
        php_info = verificar_php(php_bin)
    except Exception as exc:
        erro(str(exc))
        return 1
    info(f"PHP {php_info['version']} pronto ({php_bin})")

    if not SCHEMA_PATH.is_file():
        erro(f"Schema não encontrado em {SCHEMA_PATH}")
        return 1

    env_atual = ler_env(ENV_PATH)
    host = args.host or env_atual.get("DB_HOST") or "127.0.0.1"
    porta_pref = args.port or (int(env_atual["DB_PORT"]) if env_atual.get("DB_PORT", "").isdigit() else None)
    porta_mysql = detectar_porta_mysql(host, porta_pref)
    if not porta_mysql:
        erro(f"MySQL não detectado em {host} (portas 3306/3307). Inicie o MySQL (ex.: XAMPP Control Panel) e execute novamente.")
        return 1
    info(f"MySQL acessível em {host}:{porta_mysql}")

    usuario = args.user if args.user is not None else (env_atual.get("DB_USERNAME") or "root")
    senha = args.password if args.password is not None else env_atual.get("DB_PASSWORD", "")
    banco = args.db or env_atual.get("DB_DATABASE") or "circuito"

    if not testar_conexao_mysql(php_bin, host, porta_mysql, usuario, senha):
        if sys.stdin.isatty() and args.password is None and not args.check:
            aviso(f"Não foi possível autenticar no MySQL como '{usuario}'. Informe as credenciais:")
            novo_user = input(f"Usuário MySQL [{usuario}]: ").strip()
            if novo_user:
                usuario = novo_user
            senha = getpass.getpass("Senha MySQL: ")
        if not testar_conexao_mysql(php_bin, host, porta_mysql, usuario, senha):
            erro("Falha de autenticação no MySQL. Use --user e --password ou ajuste seu .env.")
            return 1
    info(f"Conexão MySQL autenticada ({usuario}@{host}:{porta_mysql})")

    if args.check:
        info("Verificação concluída com sucesso (--check).")
        return 0

    garantir_pastas_upload()
    app_url = f"http://127.0.0.1:{args.serve_port}"
    if not ENV_PATH.is_file() or args.force_env:
        gerar_env_local(host, porta_mysql, banco, usuario, senha, app_url)
        info(f".env configurado para ambiente local ({app_url})")
    else:
        info(".env existente preservado (use --force-env para regerar)")

    try:
        res_db = preparar_banco_e_schema(php_bin, host, porta_mysql, usuario, senha, banco, seed_demo=True)
    except Exception as exc:
        erro(f"Erro ao aplicar schema no banco '{banco}': {exc}")
        return 1
    info(f"Banco '{banco}' sincronizado ({res_db['tabelas']} tabelas prontas)")

    if res_db.get("demo_criadas"):
        print("\nContas locais de demonstração criadas (acesso via modo Local):")
        print("  - Admin:         login = admin         | senha = 123456")
        print("  - Laboratorista: login = laboratorista | senha = 123456")
        print("  - Estudante:     login = estudante     | senha = 123456")

    if args.no_serve:
        print(f"\nAmbiente pronto. Para iniciar manualmente:\n  \"{php_bin}\" -S 127.0.0.1:{args.serve_port} -t public")
        return 0

    url_login = f"{app_url}/login.php"
    print(f"\nServidor local iniciando em: {url_login}")
    print("Pressione Ctrl+C para encerrar.\n")
    try:
        proc = subprocess.run([php_bin, "-S", f"127.0.0.1:{args.serve_port}", "-t", str(PUBLIC_DIR)], check=False)
        return proc.returncode
    except KeyboardInterrupt:
        print("\nServidor encerrado.")
        return 0


if __name__ == "__main__":
    raise SystemExit(main())
