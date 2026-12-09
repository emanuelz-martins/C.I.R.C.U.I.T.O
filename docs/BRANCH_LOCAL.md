# Regras da Branch `local` vs `main` — C.I.R.C.U.I.T.O.

A branch `local` existe exclusivamente para **desenvolvimento e testes em ambiente local (XAMPP)**, enquanto a branch `main` representa a versão oficial de produção com deploy automático no Alwaysdata (`.github/workflows/deploy.yml`).

---

## Diferenças entre `main` e `local`

| Aspecto | Branch `main` (Produção) | Branch `local` (Testes locais) |
|---|---|---|
| **Deploy automático (Alwaysdata)** | Ativo a cada push em `main` | Não faz deploy em produção |
| **Entrada no login (`public/login.php`)** | Somente **SIGAA** e **Google Auth** institucional IFFar (acesso local bloqueado na interface e no servidor) | **SIGAA**, **Google Auth aberto para qualquer conta Google**, opção **Local** (`tipo_acesso = teste`) e botão **Entrar como visitante** |
| **Escolha de perfil (`public/escolher_perfil.php`)** | Não disponível (somente administradores definem perfis) | Após entrar por **Google**, **SIGAA** ou **Visitante**, o usuário escolhe livremente entre **Aluno** ou **Laboratorista** (associado automaticamente à conta) e pode alternar pelo menu **Trocar perfil** |
| **Rodapé do painel do administrador (`public/pages_admin/index.php`)** | Sem rodapé; painel centralizado sem rolagem no desktop (atalhos *Entrar como Estudante/Laboratorista* ficam no menu do usuário) | **Mantém o rodapé `sobre_projeto.php`** para diferenciar visualmente o ambiente de testes (com os botões *Entrar como Estudante* e *Entrar como Laboratorista*) |
| **Rodapé do painel do laboratorista (`public/pages_laboratorista/index.php`)** | Sem rodapé; painel centralizado sem rolagem no desktop | **Mantém o rodapé `sobre_projeto.php`** para diferenciar visualmente o ambiente de testes |
| **Rodapé do painel do estudante (`public/index.php`)** | **Mantido** normalmente | **Mantido** normalmente |
| **Setup automatizado (`scripts/requirements.py`)** | Não incluído | Incluído para configuração e execução local |

---

## Regras de Manutenção

1. **Atualização constante a partir da `main`:** toda correção, melhoria ou funcionalidade nova aplicada na `main` deve ser trazida regularmente para a `local`, garantindo que o ambiente de testes reflita sempre o estado atual do sistema.
2. **Preservação obrigatória das diferenças de teste:** ao atualizar a `local` com a `main`, **nunca** remover da `local`:
   - a opção de entrada **Local** em `public/login.php`;
   - o rodapé `sobre_projeto.php` nas telas principais de administrador e laboratorista (que serve como diferenciador visual imediato do ambiente local);
   - o script `scripts/requirements.py`.
3. **Fluxo em mão única (`main` → `local`):** alterações de produção entram na `main` e são propagadas para a `local`. **Nunca** faça merge direto da `local` para a `main`, evitando publicar o login Local ou os rodapés administrativos no ambiente online do Alwaysdata.

---

## Como atualizar a `local` mantendo as diferenças

```bash
git checkout local
git fetch origin
git merge origin/main
# Se algum conflito afetar login.php ou os rodapés dos painéis admin/laboratorista,
# mantenha as novidades da main preservando a opção Local e o include sobre_projeto.php.
git push origin local
```
