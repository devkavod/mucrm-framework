# Como contribuir

Obrigado por querer ajudar o MUCRM Framework. Correção de bug, funcionalidade nova,
teste ou documentação: tudo é bem-vindo.

## Antes de começar

- **Bug:** abra uma [issue](https://github.com/devkavod/mucrm-framework/issues/new/choose)
  com os passos para reproduzir. Se você já tem a correção, pode mandar o pull request direto.
- **Funcionalidade nova:** abra uma issue de sugestão antes de programar. Assim a gente
  combina o jeito certo e você não perde tempo com algo que não vai entrar.
- **Falha de segurança:** não abra issue pública. Veja o [SECURITY.md](SECURITY.md).

## Preparar o ambiente

Requisitos: PHP 8.1 ou mais novo, Composer e Node.js 20.19+ (só para os testes de JS).

```bash
git clone https://github.com/SEU-USUARIO/mucrm-framework.git
cd mucrm-framework
composer install
composer test                        # testes de PHP
node --test tests/js/*.test.mjs      # testes do runtime JS
```

Os testes com serviços reais (MySQL, PostgreSQL, SQL Server, Redis e S3) só rodam com as
variáveis `MUCRM_TEST_*`; o [ci.yml](.github/workflows/ci.yml) mostra todas preenchidas. Use
serviços descartáveis: os testes criam e apagam bancos `mucrm_t_*`. Sem elas, são pulados.

Para testar sua mudança num projeto de verdade, aponte o `composer.json` do projeto para
a sua cópia local:

```json
"repositories": [{ "type": "path", "url": "../mucrm-framework" }]
```

## Passo a passo

1. Faça um fork do repositório e crie um branch a partir do `main`
   (ex.: `corrige-upload-gif`).
2. Faça a mudança **com testes**: o teste que mostra o bug, ou o que cobre a
   funcionalidade nova.
3. Rode `composer test` (e os testes de JS, se mexeu em `resources/js`).
4. Mudou algo que o usuário vê? Escreva no [CHANGELOG.md](CHANGELOG.md), na seção do topo,
   e atualize o README se for o caso.
5. Abra o pull request para o `main` explicando o que muda e por quê.

O GitHub Actions roda os testes em todas as versões de PHP suportadas. O pull request só
entra com tudo verde e depois da revisão.

## Regras de código

- **Nomes em snake_case:** classes, métodos, funções e arquivos
  (`storage_url()`, `class about_command`, `about_command.php`). Siga o código ao redor.
- **Constantes em `UPPER_SNAKE_CASE`**. Bibliotecas externas e interfaces do PHP mantêm os
  nomes delas; Vue, React e TypeScript seguem as convenções próprias.
- **Comentários do motor (`engine/`) em inglês e mensagens para o usuário em português**,
  curtos e diretos: diga o porquê, não o óbvio.
- **Sintaxe do PHP 8.1**, a versão mínima: nada de `readonly class`, tipo `true` ou constante
  em trait.
- **SQL nos quatro bancos** (MySQL, MariaDB, PostgreSQL e SQL Server): o que muda entre eles
  fica na gramática. No Redis, só comandos nativos, sem Lua.
- **Código simples:** prefira o direto e legível a uma abstração esperta. Uma função faz
  uma coisa.
- **Sem dependência nova** no `composer.json` sem combinar antes numa issue. O framework
  roda sem SDKs externos (o S3, por exemplo, é curl puro).
- **Não quebre projetos:** versões menores (3.3 → 3.4) nunca podem exigir mudança no
  projeto de quem usa. Mudança que quebra só entra em versão maior, combinada antes.
- **URL de rota nomeada é `to()`**, no PHP e no JS.

## Commits

Mensagem curta no título, em português, dizendo o que muda
(`Upload aceita GIF animado`). No corpo, o porquê, se não for óbvio.

## Licença

Ao enviar um pull request, você concorda que a sua contribuição seja distribuída sob a
[licença MIT](LICENSE) do projeto.
