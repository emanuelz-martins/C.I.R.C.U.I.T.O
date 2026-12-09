<p align="center">
  <img src="assets/circuito.svg" alt="C.I.R.C.U.I.T.O." width="72">
</p>

<h1 align="center">C.I.R.C.U.I.T.O.</h1>

<p align="center">
  <strong>Controle Integrado de Registro e Catálogo Unificado de Itens Tecnológicos e Operacionais</strong>
</p>

<p align="center">
  <a href="https://github.com/emanuelz-martins/C.I.R.C.U.I.T.O/actions/workflows/deploy.yml"><img src="https://github.com/emanuelz-martins/C.I.R.C.U.I.T.O/actions/workflows/deploy.yml/badge.svg" alt="Deploy Alwaysdata"></a>
  <a href="https://circuito.alwaysdata.net"><img src="https://img.shields.io/badge/Alwaysdata-Online-22c55e?style=flat" alt="Alwaysdata Online"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/PHP-8.0%2B-4f5b93?style=flat" alt="PHP 8.0+"></a>
  <a href="src/database/seeds/schema.sql"><img src="https://img.shields.io/badge/MySQL-InnoDB-00758f?style=flat" alt="MySQL InnoDB"></a>
  <a href="https://github.com/emanuelz-martins/C.I.R.C.U.I.T.O/tree/local"><img src="https://img.shields.io/badge/branch-local-16a34a?style=flat" alt="Branch local"></a>
  <a href="https://github.com/emanuelz-martins/C.I.R.C.U.I.T.O/issues"><img src="https://img.shields.io/github/issues/emanuelz-martins/C.I.R.C.U.I.T.O?color=22c55e" alt="Issues"></a>
</p>

<p align="center">
  <img src="assets/painel-estudante.png" alt="Painel inicial do estudante no C.I.R.C.U.I.T.O." width="100%">
</p>

---

## Perfis de Usuário & Autenticação

| Perfil | Acesso |
|---|---|
| **Estudante** | Catálogo, carrinho, agendamento e acompanhamento de pedidos, renovação, perfil, notificações |
| **Laboratorista** | Atendimento e posse de pedidos, devoluções, estoque, cadastro de itens e categorias, relatórios, avisos |
| **Administrador** | Gestão de perfis e contas, bloqueio/banimento, avisos fixados, relatórios recebidos e gerenciais, visualização de painéis |

| Método | Validação | Perfil aplicado |
|---|---|---|
| **Google** | ID token RS256 assinado pelo Google; domínio e formato do e-mail institucional IFFar validados no servidor | Novos usuários começam como `estudante`; mantém o perfil atribuído pelo administrador |
| **SIGAA** | Serviço institucional do IFFar (`tipo=S`) com confirmação obrigatória de nome e e-mail no primeiro acesso | Novos usuários começam como `estudante`; mantém o perfil atribuído pelo administrador |
| **Local** *(somente branch `local`)* | Login e senha com hash (`password_verify`) armazenados no banco local para testes | Mantém o perfil salvo no banco |

---

## Estrutura do Projeto

[Regras de pedidos, carrinho e estoque](README_REGRAS_PEDIDOS.md)

```text
C.I.R.C.U.I.T.O/
├── .github/
│   └── workflows/
│       └── deploy.yml                # Deploy automático para Alwaysdata (somente branch main)
├── assets/                           # Imagens institucionais e capturas usadas no repositório/README
│   ├── circuito.svg
│   └── painel-estudante.png
├── docs/                             # Documentações, guias de configuração e regras de negócio
│   ├── ATUALIZACAO_PHPMYADMIN.md
│   ├── BRANCH_LOCAL.md
│   ├── EMAIL_CONTA.md
│   ├── LOGIN_GOOGLE.md
│   ├── PAINEL_LABORATORISTA.md
│   ├── PERFIS_ACESSO.md
│   ├── REGRAS_IMAGENS.md
│   └── REGRAS_PEDIDOS_LAB.md
├── public/                           # Webroot servido pelo Apache / PHP
│   ├── index.php                     # Catálogo e painel principal do estudante
│   ├── login.php                     # Login (Google institucional, SIGAA e Local)
│   ├── google_login.php              # Endpoint de autenticação Google
│   ├── conta_email.php               # Confirmação e troca de e-mail por código
│   ├── perfil.php                    # Perfil pessoal, tema claro/escuro e recorte de avatar
│   ├── logout.php                    # Encerramento de sessão
│   ├── api/                          # Endpoints JSON (carrinho, notificações, perfil, pedidos, e-mail)
│   ├── assets/
│   │   ├── css/                      # Tema claro/escuro, calendário, recorte de foto e relatórios
│   │   ├── img/
│   │   │   ├── componentes/          # Uploads de fotos dos componentes (ignorado no Git)
│   │   │   ├── perfil/               # Uploads recortados de fotos de perfil (ignorado no Git)
│   │   │   └── sempre/               # Ícones, fundos e assets fixos da interface e dos e-mails
│   │   └── js/                       # Scripts de tema, calendário, notificações, Google e recorte
│   ├── includes/                     # Auth guard, cabeçalho, menus, pré-bloqueio e modais compartilhados
│   ├── pages_aluno/                  # Carrinho, item, meus pedidos, arquivados, detalhe e notificações
│   ├── pages_laboratorista/          # Dashboard, atendimento de pedidos, catálogo, usuários e relatórios
│   └── pages_admin/                  # Dashboard, perfis, controle de contas, dados gerais e relatórios
├── src/
│   ├── config/                       # Conexão PDO, carregamento de .env e autenticação SIGAA
│   ├── controllers/                  # Controlador de geração, visualização e exportação de relatórios
│   ├── database/
│   │   ├── migrations/               # Migrações SQL incrementais e idempotentes
│   │   ├── seeds/schema.sql          # Schema consolidado completo (21 tabelas)
│   │   └── README.md
│   ├── services/                     # Serviços de e-mail, Google, foto de perfil, histórico, notificações, relatórios e usuários
│   ├── vendor/                       # Bibliotecas embutidas (PHPMailer, FPDF, firebase/php-jwt)
│   └── views/                        # Views compartilhadas de relatórios e rodapé administrativo
├── tests/                            # Testes automatizados de integração local (XAMPP)
├── .env.example                      # Modelo de variáveis de ambiente
└── README.md
```

---

## Como rodar local

```bash
git clone -b local --single-branch https://github.com/emanuelz-martins/C.I.R.C.U.I.T.O.git
cd C.I.R.C.U.I.T.O
python scripts/requirements.py
```

---

## Banco de Dados

| Tabela | Principais campos | Como funciona |
|---|---|---|
| `Usuario` | `id_user`, `nome`, `login`, `hash_senha`, `tipo_perfil`, `email`, `email_verificado_em`, `google_sub`, `forma_login`, `foto_perfil`, `bloqueado`, `bloqueio_pedidos` | Centraliza contas de estudantes, laboratoristas e administradores, credenciais locais, vínculo Google/SIGAA, perfil, avatar recortado e estados de bloqueio/banimento. |
| `Email_Verificacao` | `id_user`, `desafio`, `sessao_hash`, `email_novo`, `codigo_hash`, `expira_em`, `tentativas` | Armazena o desafio ativo de confirmação/troca de e-mail com código de 6 dígitos em hash HMAC, validade de 10 minutos e limite de 5 tentativas. |
| `Email_Limite` | `chave`, `janela`, `usos`, `atualizado_em` | Controla rate limiting persistente por usuário e por IP para envio e validação de códigos de e-mail, sobrevivendo a troca de sessão. |
| `Categoria` | `id_cat`, `nome` | Agrupa os componentes do laboratório em seções exibidas no catálogo e nos filtros de relatórios. |
| `Componente` | `id_comp`, `id_cat`, `nome`, `descricao`, `imagem_url`, `qtd_disponivel`, `qtd_max_user`, `qtd_minima`, `status_atual` | Cadastro dos itens emprestáveis, com controle de saldo em estoque, limite máximo por estudante, alerta de estoque mínimo e disponibilidade. |
| `Movimentacao_Estoque` | `id_mov`, `id_comp`, `id_user`, `tipo`, `quantidade`, `data_hora`, `motivo` | Registra o histórico de entradas, saídas e ajustes manuais de quantidade dos componentes do laboratório. |
| `Pedido` | `id_pedido`, `id_user`, `id_laboratorista_responsavel`, `nome_laboratorista_responsavel`, `fluxo_livre_laboratoristas`, `status`, `data_criacao`, `data_atualizacao`, `data_retirada_prevista`, `data_devolucao_prevista`, `data_retirada_real`, `data_devolucao_real` | Representa cada solicitação de empréstimo, datas previstas e efetivas, posse do atendimento pelo laboratorista e máquina de estados (`enviado` até `finalizado`/`negado`/`cancelado`). |
| `Item_Pedido` | `id_item`, `id_pedido`, `id_comp`, `qtd_solicitada`, `qtd_aprovada`, `estado_devolucao` | Relaciona os componentes e quantidades solicitadas/aprovadas dentro de cada pedido e o estado na devolução. |
| `Pedido_Historico` | `id_historico`, `id_pedido`, `status`, `descricao`, `id_ator`, `nome_ator`, `papel_ator`, `criado_em` | Mantém a linha do tempo cronológica de cada pedido, registrando data/hora, o que aconteceu e qual laboratorista/usuário executou cada etapa. |
| `Renovacao` | `id_renovacao`, `id_pedido`, `nova_data`, `prazo_opcao`, `data_solicitada`, `justificativa`, `status`, `motivo` | Controla pedidos de prorrogação de prazo solicitados pelo estudante durante empréstimos em andamento e a aprovação ou negação pelo laboratorista. |
| `Ocorrencia` | `id_ocorrencia`, `id_item`, `tipo`, `descricao`, `custo_reposicao` | Registra avarias, perdas ou inutilizações associadas a itens emprestados em um pedido. |
| `Pedido_Atraso_Nota` | `id_nota`, `id_pedido`, `id_user`, `id_laboratorista`, `status`, `obrigatoria`, `created_at` | Vincula alertas e acompanhamento de atraso a pedidos vencidos, alimentando o pré-bloqueio automático do estudante. |
| `Pedido_Atraso_Mensagem` | `id_msg`, `id_nota`, `autor_tipo`, `mensagem`, `created_at` | Guarda registros históricos de mensagens trocadas em notas de atraso de pedidos. |
| `Notificacao` | `id_not`, `id_user`, `id_pedido`, `titulo`, `mensagem`, `tipo`, `humor`, `lida`, `data` | Armazena avisos manuais (`aviso`/`aviso_adm`) e alertas automáticos de pedidos, marcados como lidos automaticamente ao visualizar a aba correspondente. |
| `Aviso_Usuario_Fixado` | `id_admin`, `posicao`, `id_user` | Permite a cada administrador fixar até 3 usuários no topo da tela de avisos de forma individual. |
| `Relatorio` | `id_relatorio`, `id_autor`, `nome_autor`, `tipo`, `chave_geracao`, `filtros_json`, `conteudo_json`, `total_registros`, `criado_em`, `enviado_em`, `lido` | Salva snapshots imutáveis de relatórios (`estoque`, `emprestimos`, `gerencial`) para consulta no histórico, exportação em PDF/CSV, envio ao admin e controle de leitura. |
| `Relatorio_Pedido` | `id_relatorio`, `id_pedido` | Tabela associativa que vincula os pedidos incluídos em cada relatório gerado ou enviado ao administrador. |
| `Log_Auditoria` | `id_log`, `id_user`, `origem_ip`, `acao`, `tabela_afetada`, `detalhes_json`, `data_hora` | Registra trilha de auditoria de ações sensíveis (login, confirmação de e-mail, emissão/exportação de relatórios e operações administrativas). |
| `Turma` | `id_turma`, `nome`, `descricao` | Mantém as categorias de turmas cadastradas pelo administrador para organização dos estudantes. |
| `Termo_Uso` | `id_termo`, `versao`, `texto_completo`, `data_publicacao` | Versiona os termos de uso do sistema de empréstimos. |
| `Termo_Aceito` | `id_aceite`, `id_user`, `id_termo`, `data_aceite`, `ip_usuario` | Registra a comprovação de aceite dos termos de uso por usuário, data e IP. |

---

## Regras Básicas do Programa

| Documento | Assunto |
|---|---|
| [`docs/REGRAS_PEDIDOS_LAB.md`](docs/REGRAS_PEDIDOS_LAB.md) | Posse de atendimento de pedidos pelo laboratorista (fluxo Sim/Não, bloqueio entre laboratoristas e liberação para modo aberto) |
| [`docs/PAINEL_LABORATORISTA.md`](docs/PAINEL_LABORATORISTA.md) | Máquina de estados dos pedidos, gestão de catálogo, cadastro de itens, bloqueio de usuários e tipos de notificações |
| [`docs/PERFIS_ACESSO.md`](docs/PERFIS_ACESSO.md) | Gestão de perfis (Aluno, Laboratorista, Administrador), filtros de bloqueados/banidos e fixação de usuários em avisos |
| [`docs/LOGIN_GOOGLE.md`](docs/LOGIN_GOOGLE.md) | Regras de domínios institucionais do IFFar, validação RS256 no servidor e configuração do Google Identity Services |
| [`docs/EMAIL_CONTA.md`](docs/EMAIL_CONTA.md) | Obrigatoriedade de nome e confirmação de e-mail no primeiro acesso SIGAA, troca de e-mail por código e configuração SMTP |
| [`docs/REGRAS_IMAGENS.md`](docs/REGRAS_IMAGENS.md) | Diretórios, validação de formato/tamanho e substituição de fotos de perfil e imagens de componentes |
| [`docs/ATUALIZACAO_PHPMYADMIN.md`](docs/ATUALIZACAO_PHPMYADMIN.md) | Procedimento seguro de backup e importação do `schema.sql` no phpMyAdmin antes de publicar alterações |
| [`docs/BRANCH_LOCAL.md`](docs/BRANCH_LOCAL.md) | Funcionamento da branch `local` para testes, diferenças em relação à `main` (login Local e rodapés nos painéis admin/laboratorista) e regra de atualização contínua |
| [`src/database/README.md`](src/database/README.md) | Referência rápida do modelo físico MySQL e importação do schema |

---

## Ambiente de Demonstração para Visitantes

Quer testar o **C.I.R.C.U.I.T.O.** sem precisar de vínculo institucional? Acesse o ambiente de visitantes (baseado na branch `local`), onde é possível entrar diretamente como **Visitante**, com **qualquer conta Google** ou pelo **SIGAA**, escolhendo livremente entre os perfis de **Aluno** e **Laboratorista**:

**[Acessar ambiente de visitantes (iffarcircuito.alwaysdata.net)](https://iffarcircuito.alwaysdata.net/)**
