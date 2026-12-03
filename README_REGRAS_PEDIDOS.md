# Regras de pedidos, carrinho e estoque

## Pedidos ativos do estudante

- O limite padrão é de **5 pedidos ativos por estudante**. O administrador pode ajustar esse número no painel administrativo. O mesmo limite vale para todas as contas de estudante.
- Pedidos pendentes de aprovação ocupam vaga desde o envio. A vaga é liberada quando o pedido é negado, cancelado ou registrado pelo laboratorista como devolvido.
- **Meus pedidos** abre na lista de ativos, com situação, prazo quando disponível e acesso ao detalhe. A aba **Vagas** no perfil do estudante mostra quantas vagas estão ocupadas e quantas estão livres. A aba **Histórico** mantém a lista de pedidos do perfil.
- Com todas as vagas ocupadas, o estudante pode montar e editar o carrinho. O servidor verifica o limite ao enviar e preserva o carrinho se bloquear o envio. Dois envios simultâneos da mesma conta passam pela mesma verificação, em sequência.
- Cada componente continua sujeito ao limite por usuário definido no catálogo e ao saldo disponível para empréstimo.

## Carrinho e busca

- Ao sair e entrar novamente no mesmo navegador, a conta recupera os componentes e quantidades salvos. Cada conta tem seu próprio carrinho, mesmo em um computador compartilhado. As datas e o motivo são preenchidos no envio.
- Na visualização de estudante do administrador, o carrinho de demonstração fica na sessão. O envio de pedidos é exclusivo da conta de estudante.
- Inclusões, alterações de quantidade e remoções são gravadas. Se um item ficar indisponível, ele permanece no carrinho, aparece com o aviso em vermelho e pode ser removido. O carrinho só é limpo depois que o pedido é gravado com sucesso.
- A busca aceita o nome do componente e da categoria. Enter e a lupa executam a pesquisa. Limpar o campo volta ao catálogo completo.

## Estoque e aprovação

- **Em estoque** soma as unidades aptas, reservadas, em manutenção e indisponíveis. Unidades emprestadas aparecem separadamente e voltam ao estoque após a devolução conforme a avaliação do laboratorista.
- O mínimo protege uma parte do saldo de unidades aptas. Com **5 aptas e mínimo 4**, há **1 para empréstimo**. Com **4 aptas e mínimo 4**, a situação geral fica **Indisponível**. As quatro unidades protegidas continuam no estoque e na contagem de aptas.
- A situação geral do item é calculada a partir do saldo que pode ser emprestado. O laboratório pode editar as quantidades e o mínimo. A quantidade de unidades indisponíveis tem sua própria contagem.
- Se o saldo for alterado enquanto a edição está aberta, o catálogo pede que o laboratorista reabra o item e confira as quantidades antes de salvar.
- O estudante continua vendo itens indisponíveis no catálogo. O saldo permitido é validado ao adicionar ao carrinho, ao enviar e novamente quando o laboratorista aprova. A aprovação reserva unidades. A retirada tira essas unidades do total em estoque.

## Acompanhamento e administração

- Após a retirada, o estudante vê **Devolução pendente** e um aviso **Em atraso** se o prazo venceu. O laboratorista e o administrador veem **Aguardando devolução** nos pedidos em andamento. O botão **Pedido devolvido** abre a avaliação. Após o registro, o pedido aparece como **Devolvido**.
- **Gerenciar usuários** reúne editar perfil, alterar acesso, mandar aviso e bloquear ou desbloquear. A edição de perfil omite o campo Descrição e preserva o conteúdo que já existia no banco.
- O laboratorista cria, consulta e envia relatórios. Pode excluir um relatório próprio enquanto ele ainda for um rascunho. O servidor bloqueia a exclusão após o envio.
- O administrador consulta relatórios recebidos e gerenciais antigos, baixa PDF ou CSV e pode arquivar relatórios recebidos. O arquivamento vale para a conta que o fez. O relatório continua disponível para download em **Arquivados** e aparece em **Recebidos** para os demais administradores.
- Os tipos disponíveis para geração são **Estoque** e **Empréstimos**. O fluxo de pedir informações ao laboratorista pelos relatórios e o botão **Notificar Lab.** dos pedidos foram descontinuados. Os avisos individuais de **Gerenciar usuários** continuam disponíveis.

## Banco de dados

- Instalação nova. Use o [schema completo](src/database/seeds/schema.sql).
- Instalação existente. Aplique a [migração incremental do carrinho e dos limites](src/database/migrations/20261203_carrinho_limite_pedidos.sql) no banco usado pelo site. Ela cria as tabelas `Carrinho_Item` e `Configuracao_Pedidos`, que guardam as quantidades do carrinho por conta e navegador e o limite de pedidos ativos.
- Se o banco ainda precisar da tabela `Relatorio_Arquivado`, aplique também a [migração de arquivamento individual](src/database/migrations/20261203_relatorios_arquivamento.sql). Ambas podem ser executadas novamente em bancos que já as receberam.

## Validação no XAMPP

1. Preencha as cinco vagas de um estudante. Tente enviar um sexto pedido e confira o aviso e o carrinho. Registre uma devolução, uma recusa ou um cancelamento e tente enviar novamente.
2. Adicione itens, altere as quantidades, remova um item e teste logout e login. Entre com outra conta no mesmo navegador para conferir a separação.
3. Com mínimo 4, compare os saldos aptos 3, 4 e 5. Confira também o saldo quando o laboratório aprova, registra a retirada e finaliza a devolução.
4. Envie um relatório e arquive-o com um administrador. Confira o mesmo relatório em **Recebidos** de um segundo administrador e baixe PDF e CSV pela aba **Arquivados** do primeiro.
