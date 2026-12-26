<p align="center">
  <a href="https://mucrm.com.br">
    <img src="https://mucrm.com.br/docs/icon.png" alt="MUCRM" width="96">
  </a>
</p>

<h1 align="center">MUCRM Framework</h1>

<p align="center">
  Framework PHP full stack: rotas, ORM, migrations, filas, agendador, WebSocket, templates e Inertia (Vue e React).
</p>

<p align="center">
  <a href="https://packagist.org/packages/devkavod/mucrm-framework"><img src="https://img.shields.io/packagist/v/devkavod/mucrm-framework" alt="Versão"></a>
  <a href="https://packagist.org/packages/devkavod/mucrm-framework"><img src="https://img.shields.io/packagist/php-v/devkavod/mucrm-framework" alt="PHP"></a>
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/devkavod/mucrm-framework" alt="Licença"></a>
  <a href="https://github.com/devkavod/mucrm-framework/actions/workflows/ci.yml"><img src="https://github.com/devkavod/mucrm-framework/actions/workflows/ci.yml/badge.svg" alt="Testes"></a>
</p>

---

## Sobre

O **MUCRM Framework** é o núcleo (engine) da plataforma MUCRM. Ele reúne roteamento, ORM, migrations,
filas, agendador, templates e segurança em um único pacote, para que a sua aplicação se concentre
apenas nas regras do negócio.

É gratuito e de código aberto, sob a [licença MIT](LICENSE): pode ser usado em projetos pessoais e
comerciais.

## Recursos

- **Roteamento** com parâmetros tipados, rotas nomeadas, grupos, prefixos e middlewares
- **ORM** com relacionamentos (`has_one`, `has_many`, `belongs_to`, `belongs_to_many`), eager loading, casts, eventos e UUIDs
- **Query Builder** para MySQL/MariaDB, SQL Server e PostgreSQL (leitura/escrita com réplica opcional)
- **Migrations** e Schema Builder (MySQL/MariaDB, SQL Server e PostgreSQL)
- **Tradutor** do motor (`__()`, fallback e plural) para validação e erros HTTP
- **Drivers** de cache, sessão, fila e rate limit (arquivo/banco ou Redis) e `php mucrm docker`
- **Templates** `.mucrm.php` com temas, layouts, stacks de CSS/JS e paginação
- **Inertia** com Vue ou React (protocolo v3), Vite e `to()` no JavaScript sem declarar rotas
- **Autenticação** por guards (usuário, administrador) e tokens de API
- **Filas e agendador** com jobs assinados e expressões cron
- **Segurança**: CSRF, rate limiting, CSP/HSTS/`frame-ancestors`, criptografia, hashing e validação de uploads
- **Cache** em arquivos, **logs** por canal (com `request_id` no ciclo) e **e-mail** via SMTP
- **Cliente HTTP** (cURL) com `timeout()`, `retry()`, `http_fake` e `X-Request-ID`
- **CLI** com geradores de código, migrations e manutenção de cache

## Requisitos

- PHP **8.1** ou superior
- Extensões: `curl`, `json`, `openssl`, `pdo`
- Driver PDO do banco utilizado: `pdo_sqlsrv`, `pdo_dblib`, `pdo_mysql` ou `pdo_pgsql`
- Recomendadas: `fileinfo`, `gd` e `mbstring`; em Linux, `pcntl` para o limite de tempo dos jobs

## Instalação

```bash
composer require devkavod/mucrm-framework
```

## Estrutura da aplicação

O framework resolve todos os caminhos a partir da raiz da aplicação:

```
minha-aplicacao/
├── app/
│   ├── http/                   # Handlers, middlewares e data objects
│   ├── modules/                # Módulos (handlers, models e rotas)
│   └── shared/                 # Jobs, models e serviços compartilhados
├── bootstrap/
│   ├── app.php                 # Inicialização do framework
│   └── helpers.php             # Helpers globais da sua aplicação
├── config/                     # Configurações (system.php, app.php, ...)
├── database/migrations/
├── public/                     # Raiz do site: index.php, build do Vite, imagens, uploads
├── routes/
├── storage/                    # Cache, logs e arquivos gerados (requer escrita)
├── themes/
└── mucrm                       # CLI
```

Como no Laravel, o domínio aponta para `public/`: o resto do projeto (config, vendor, app)
fica fora do alcance do navegador. A rota vem da URL, então a configuração padrão de
Laravel dos servidores (Apache com o `.htaccess` de `public/`, ou nginx com
`try_files $uri $uri/ /index.php?$query_string;`) já funciona. Onde o domínio não pode
apontar para `public/` (hospedagem compartilhada, XAMPP em subpasta), o `.htaccess` da raiz
do skeleton manda tudo para `public/`. Para desenvolver: `php mucrm serve`.

Os assets de temas (`themes/{tema}/assets`) e de módulos (`app/modules/{módulo}/views/assets`)
ficam onde estão: as URLs `/themes/{tema}/assets/...` e `/modules/{módulo}/assets/...` são
entregues pelo framework. No deploy, `php mucrm assets:publish` copia esses arquivos para
`public/` e o servidor web passa a entregá-los direto.

Os models ficam em `app/shared/models` (os de um módulo só, em `app/modules/{modulo}/models`).
O login (`auth::attempt()`, `auth()`) usa `app/shared/models/user.php`.
Com `auth::attempt($credentials, true)`, o aparelho continua conectado por 30 dias sem uso.
O prazo fica em `remember.days`, no `config/auth.php`.

No `composer.json` da aplicação, registre o autoload do seu código:

```json
"autoload": {
    "psr-4": {
        "MUCRM\\": "app/"
    },
    "files": [
        "bootstrap/helpers.php"
    ]
}
```

As constantes de caminho (`MUCRM_ROOT`, `MUCRM_BASE_PATH`, `MUCRM_APP_PATH`) vêm do próprio
pacote: o Composer carrega `engine/autoload.php`, que acha a raiz da aplicação sozinho.

O arquivo `bootstrap/helpers.php` é o local para as funções globais da sua aplicação. Elas ficam
disponíveis em todo o projeto, inclusive nas views, junto com os helpers do framework.

## Início rápido

**`bootstrap/app.php`**

```php
<?php

use MUCRM\engine\core\kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

kernel::boot(dirname(__DIR__));

return kernel::class;
```

**`public/index.php`**

```php
<?php

ob_start();

$app = require __DIR__ . '/../bootstrap/app.php';

$app::handle_request();
```

**`routes/web.php`**

```php
<?php

use MUCRM\engine\support\facades\uri;
use MUCRM\http\web\handlers\home_handler;

uri::get('/', [home_handler::class, 'index'])->name('home');

uri::group(['prefix' => 'admin', 'middleware' => ['auth:user']], function () {
    // rotas protegidas
});
```

**Model**

```php
<?php

namespace MUCRM\modules\post\models;

use MUCRM\engine\database\schema;

class post extends schema
{
    protected string $table = 'posts';

    protected $fillable = ['title', 'content', 'active'];

    protected $casts = ['active' => 'boolean'];
}
```

## Stacks: PHP, Vue ou React

A stack das views fica em `config/system.php`: `'stack' => 'php'` (padrão), `'vue'` ou
`'react'`. Os geradores leem esse valor e nunca perguntam:

```bash
php mucrm make:handler Home                 # app/http/home_handler.php + a view da stack
php mucrm make:handler Admin/Dashboard      # app/http/admin/dashboard_handler.php + view admin/dashboard
php mucrm make:page Admin/UserProfile       # só a view (ou a página)
php mucrm make:handler Home --module=blog   # app/modules/blog/handlers/ + app/modules/blog/views/ (vue/react: views/{stack}/)
php mucrm make:handler Admin/Products --resource   # cadastro: index/create/store/edit/update/destroy
```

Com `--resource`, cada tela tem o seu arquivo: `pages/admin/products/Index.vue`, `Create.vue`
e `Edit.vue` (na stack php, `admin/products/index.mucrm.php`, `create` e `edit`). O comando
mostra as seis rotas prontas para colar no `routes/web.php`.

| Stack   | View gerada para `Admin/UserProfile`                       | No handler                                  |
|---------|------------------------------------------------------------|---------------------------------------------|
| `php`   | `themes/{tema}/admin/user_profile.mucrm.php`               | `$this->view('admin.user_profile', [...])`  |
| `vue`   | `themes/{tema}/vue/pages/admin/UserProfile.vue`            | `inertia('admin/UserProfile', [...])`       |
| `react` | `themes/{tema}/react/pages/admin/UserProfile.jsx` (`.tsx`) | `inertia('admin/UserProfile', [...])`       |

Pastas e arquivos PHP em `snake_case`; componentes Vue/React em `PascalCase`. Na stack php, as
views `.mucrm.php` ficam na raiz do tema (e em `app/modules/{modulo}/views/` nos módulos); só
vue e react usam pasta própria. Nenhum gerador sobrescreve: se um dos
arquivos já existir, nada é criado e o comando lista os que existem.

## Inertia (Vue ou React)

```bash
php mucrm publish:inertia vue        # ou react; grava 'stack' => 'vue' no config/system.php
npm install && npm run dev           # produção: npm run build
```

O `publish:inertia` funciona em projeto existente: publica no tema ativo a root view, a
entrada JavaScript, o layout e a página `Welcome`, e na raiz o `vite.config.js`, o
`jsconfig.json` e o `config/inertia.php`. Não instala dependências: cria o `package.json` só
se não houver um e, se houver, mostra o `npm install -D ...` com o que falta.

O layout fica na própria página, não no `app.js`:

```vue
<script setup>
import AdminLayout from '@/layouts/AdminLayout.vue'

defineOptions({ layout: AdminLayout })
</script>
```

No React: `Pagina.layout = (page) => <AdminLayout>{page}</AdminLayout>`. O layout fica
montado entre duas páginas que usam o mesmo (o estado dele não se perde na navegação).

O handler devolve a página e as props; a página fica em `themes/{tema}/vue/pages` (ou
`react/pages`). Páginas de módulo usam `modulo::Pagina` e ficam em
`app/modules/{modulo}/views/{vue|react}/`.

```php
return inertia('customers/Show', [
    'customer' => $customer,
    'stats'    => inertia()->defer(fn () => customer::stats($id)),   // carregada depois
    'logs'     => inertia()->optional(fn () => $customer->logs()),   // só em partial reload
]);

res()->success('Cliente salvo.')->to('customers.index');         // chega em page.flash
inertia_location('https://pagamento.com/...');                    // sai do Inertia
```

Não há middleware para registrar. Toda página já recebe `errors`, `auth` (um item por guard
logado: `auth.user`, `auth.admin`...) e `app.name`. O que o app manda para toda página fica
no `config/inertia.php`, em `shared`:

```php
use MUCRM\shared\models\category;

return [
    'shared' => [
        'store' => fn () => [
            'name'     => config('app.server.name'),
            'whatsapp' => config('app.store.whatsapp'),
        ],
        'menu' => fn () => category::menu(),
    ],
];
```

Cada prop do `shared` vai sempre com `fn () =>`, mesmo um texto fixo. Assim o valor é
calculado na hora em que a página é montada (no Vue: `usePage().props.menu`). Sem o `fn`, ele
seria calculado ao carregar o config:

- em toda requisição, até no CLI e no `php mucrm migrate` (quando a tabela pode nem existir);
- antes de todos os arquivos de `config/` estarem lidos, então um `config('app...')` pode vir vazio;
- e o `cache:compile` de produção guardaria o valor daquele momento: um menu novo no banco
  não apareceria até compilar de novo.

Um arquivo de config com `fn () =>` fica fora do `cache:compile` e continua sendo lido de
`config/`.

Um módulo, handler ou middleware também pode compartilhar na hora (assim, `auth.permissions`
só existe nas rotas do painel):

```php
inertia()->share('cart', fn () => cart::summary());          // closure: só roda se for enviada
inertia()->share('auth.permissions', fn () => [...]);         // ponto: entra dentro de auth
inertia()->forget('app');                                     // tira uma prop padrão
```

A root view é `themes/{tema}/app.mucrm.php` (com `vite()` e `inertia_root()`).
A primeira visita manda o JSON da página (`data-page`: componente, props, url,
version) e não a lista de rotas. No `npm run dev` e no `npm run build`, o plugin
`mucrm()` coloca as rotas nomeadas no bundle, e o `to()` continua resolvendo por elas.

`res()->success()` / `error()` / `warning()` / `info()` chegam em `page.flash`. Para mostrar, leia
`$page.flash` no template; para toasts, ouça `router.on('flash', ...)` uma vez no `app.js`.

No JavaScript, `to('customers.show', { slug })`, `to.current('admin.*')`, `src()` e
`theme_src()` vêm de `@mucrm/url` e `@mucrm/asset` (no Vue, também direto no template).
As rotas nomeadas saem do router: nada é declarado à mão.

`php mucrm make:page customers/Show` cria a página no tema ativo, na stack do projeto. Com
`app.ts` / `app.tsx` no tema, a página nasce em TypeScript, e os tipos de `@mucrm/*` já vêm
no pacote. Para testar handlers, o trait `inertia_assertions` traz
`assert_inertia($response, 'customers/Show', ['customer.name' => 'Acme'])`.

O `vite.config.js` usa o plugin do framework
(`vendor/devkavod/mucrm-framework/resources/js/vite.js`): `npm run dev` grava a URL do dev
server em `public/hot` e `vite()` passa a apontar para ele, com HMR; `npm run build` gera
`public/build`.

Tema novo é só uma pasta. Crie `themes/minha_loja/vue/app.js` (ou `react/app.jsx`) e
`pages/`, e troque `system.theme` para `minha_loja`. `mucrm()` sem `input` compila a
entrada de cada tema, `<?= vite() ?>` carrega a do tema ativo, e `@/` aponta para a pasta
do próprio tema. Sem `app.mucrm.php` no tema, vale a do tema default e, sem ela, a root view do framework.

## Configuração

As configurações ficam em `config/`. As principais chaves de `config/system.php`:

| Chave                          | Descrição                                               |
|--------------------------------|---------------------------------------------------------|
| `app_key`                      | Chave secreta: cifra dados e assina a fila e as URLs    |
| `url`                          | Endereço do site. Obrigatória em produção               |
| `environment`                  | `local` ou `production`                                 |
| `timezone`                     | Fuso horário da aplicação (ex.: `America/Sao_Paulo`)    |
| `database.default`             | Driver padrão: `sqlsrv`, `dblib`, `mysql` ou `pgsql`    |
| `database.{driver}.connection` | Host, porta, banco, usuário e senha                     |

Em produção, rode `php mucrm cache:compile` para compilar configurações e rotas.

### Arquivo .env

O que muda de uma máquina para outra (banco, senhas, debug) pode ficar no `.env` da raiz,
fora do Git, e os arquivos de `config/` leem com `env()`:

```php
// config/system.php
'debug'    => env('APP_DEBUG', false),
'host'     => env('DB_HOST', '127.0.0.1'),
'password' => env('DB_PASSWORD', ''),
```

```ini
# .env
APP_DEBUG=true
DB_HOST=127.0.0.1
DB_PASSWORD="senha com espaço"
```

Uma variável do ambiente do servidor vale mais que a do `.env`. `true`, `false`, `null` e
`empty` viram os valores do PHP. Com o config compilado (`cache:compile`), depois de mudar o
`.env` rode `php mucrm cache:clear`. No deploy por releases, marque o `.env` como arquivo
compartilhado.

## Linha de comando

```bash
php mucrm                      # Lista os comandos disponíveis
```

| Comando                                         | Descrição                                   |
|-------------------------------------------------|---------------------------------------------|
| `publish:inertia {vue\|react}`                  | Publica o Inertia no tema ativo e grava a stack |
| `publish:inertia --config`                      | Gera só o `config/inertia.php`              |
| `publish:view {view}`                           | Copia uma view (módulo, engine) para o tema |
| `publish:view errors`                           | Copia todas as páginas de erro para o tema  |
| `publish:storage`                               | Cria o `config/storage.php`, se o projeto não tiver (o skeleton já traz) |
| `publish:auth`                                  | Gera o `config/auth.php` (model do login, tokens da API) |
| `publish:remember`                              | Cria a migration do "continuar conectado" (o `make:auth` já traz) |
| `publish:security`                              | Gera o `config/security.php` (CSP opcional, HSTS e cabeçalhos) |
| `publish:permissions`                           | Cria o `app/permissions.php`, se o projeto não tiver (o skeleton já traz) |
| `make:module {nome}`                            | Cria um módulo com rota, handler, view e `permissions.php` |
| `make:model {nome} [-m] [--module=]`            | Cria um model (e a migration, com `-m`)     |
| `make:handler {Nome} [--module=]`               | Cria o handler e a view (ou página) da stack |
| `make:handler {Pasta/Nome} --resource`          | Cadastro: handler + Index, Create e Edit    |
| `make:middleware {nome} [--alias=] [--module=]` | Cria um middleware                          |
| `make:job {nome} [--module=]`                   | Cria um job                                 |
| `make:event {nome} [--alias=] [--module=]`      | Cria um evento: `event::dispatch('alias')`  |
| `make:data {nome} [--module=]`                  | Cria um data object (saída e validação)     |
| `make:page {Nome} [--module=]`                  | Cria a view (ou página) da stack            |
| `make:migration --create=tabela [--module=]`    | Cria uma migration                          |
| `make:seeder {nome} [--module=]`                | Cria um seeder                              |
| `make:auth`                                     | Login, cadastro e sair (`/login`, `/register`, `/logout`) |
| `migrate [--seed]`                              | Executa as migrations pendentes (app e módulos) |
| `migrate:rollback` / `reset` / `refresh` / `fresh` / `status` | Gerencia as migrations        |
| `db:seed [--class=]`                            | Grava os dados dos seeders (`database_seeder`) |
| `about`                                         | Versão, ambiente, banco, cache, pastas e `.env`: o que precisa de atenção |
| `key:generate [--show]`                         | Gera a `APP_KEY` no `.env` (só se estiver vazia) |
| `serve [--host=] [--port=]`                     | Servidor de desenvolvimento (`public/` em http://127.0.0.1:8000) |
| `storage:prepare`                               | Pastas da `storage` com 775 e arquivos com 664 |
| `assets:publish` / `assets:clear`               | Copia (ou apaga) os assets de temas e módulos em `public/` |
| `route:list [--name=] [--method=] [--path=]`    | Lista as rotas                              |
| `permission:list [--name=]`                     | Lista as permissões e o arquivo de cada uma |
| `down [--secret] [--retry=]` / `up`             | Liga e desliga o modo manutenção (503)      |
| `cache:compile` / `cache:clear`                 | Compila ou limpa o cache                    |
| `cron:run`                                      | Enfileira os jobs agendados para o momento  |
| `jobs:run [--queue=nome]`                       | Processa os jobs da fila (ou de uma fila)   |
| `websocket:serve [--host=] [--port=]`           | Servidor das notificações na tela, sem recarregar |

## Modo manutenção

```bash
php mucrm down --secret=deploy-42   # o site responde 503; /deploy-42 libera o seu navegador
php mucrm migrate
php mucrm up                        # volta ao ar
```

Em manutenção, `cron:run` e `jobs:run` não executam nada e os jobs esperam na fila. A página
é a `errors.503` do engine; para personalizar, `php mucrm publish:view errors.503`.

## Servidor: about e /up

```bash
php mucrm about    # versão, ambiente, banco (conecta?), cache, pastas graváveis e o .env
```

O `about` termina com o que precisa de atenção: banco que não conecta, `APP_KEY` vazia,
debug ligado em produção, chaves do `.env.example` que faltam no `.env`, site em manutenção.

`GET /up` responde `200` quando está tudo no ar e `503` quando uma checagem essencial falha
(banco, cache em Redis, fila, storage, disco e WebSocket, conforme `system.health.checks`).
Use no monitor de uptime e no painel de deploy. Não
precisa registrar nada; uma rota `/up` do próprio projeto vale no lugar dela.

## Permissões por módulo

```php
// app/modules/loja/permissions.php
return [
    'product.edit' => fn (user $user, product $product) => $product->user_id === $user->id,
    '*'            => fn (user $user) => $user->role === 'gerente_loja' ? true : null,
];

can('loja.product.edit', $product);   // o nome ganha o prefixo do módulo
```

O `'*'` de um módulo roda só antes das permissões dele (`loja.*`). O `app/permissions.php`
vence: para trocar a regra de um módulo, escreva lá o nome completo. `php mucrm
permission:list` mostra todas, com o arquivo de cada uma.

## Páginas de erro

Como no Laravel: cada página de erro (`errors.404`, `errors.500`...) só define o título, o
código e a mensagem, e o layout `errors.minimal` monta o HTML. Código sem página própria usa
`errors.4xx` ou `errors.5xx`. Num handler, `abort(404)` responde com a mesma página.

```php
<?php // themes/default/errors/404.mucrm.php (php mucrm publish:view errors.404)
layout('errors.minimal', [
    'title'   => 'Página não encontrada',
    'code'    => 404,
    'message' => 'O endereço pode estar errado ou a página foi removida.',
]);
```

O que a página escrever depois do `layout()` aparece no layout, em `$content`. Para mudar o
visual de todas, publique só o layout: `php mucrm publish:view errors.minimal`. Com debug
ligado, o erro 500 mostra a tela de depuração do engine, com a mensagem e o stack trace.

## Seeders

```bash
php mucrm make:seeder brand          # database/seeders/brand_seeder.php
php mucrm db:seed                    # roda o database_seeder
php mucrm db:seed --class=brand_seeder
php mucrm migrate:refresh --seed     # recria as tabelas e grava os dados de novo
```

```php
namespace MUCRM\database\seeders;

use MUCRM\engine\database\seeders\seeder;
use MUCRM\shared\models\brand;

class brand_seeder extends seeder
{
    public function run(): void
    {
        brand::create(['name' => 'Apple', 'slug' => 'apple']);
    }
}
```

O `database_seeder` chama os outros, na ordem: `$this->call([brand_seeder::class])`.

## Agendador e filas

Configure o cron do servidor para executar o agendador e o processamento da fila a cada minuto:

```cron
* * * * * cd /caminho/da/aplicacao && php mucrm cron:run && php mucrm jobs:run
```

Os jobs ficam em `app/shared/jobs` (ou em `app/modules/{modulo}/jobs`) e definem o próprio agendamento no método `schedule()`.

Cada job controla a própria política de falha:

```php
public int $tries = 3;                // tentativas, contando a primeira
public array $backoff = [10, 30, 120]; // segundos de espera antes de cada nova tentativa
public int $timeout = 60;             // limite de execução (requer a extensão pcntl)

public function failed(Throwable $e): void
{
    // chamado quando o job falha definitivamente e vai para queue_failed_jobs
}
```

## Desenvolvimento

```bash
composer install
composer test
```

Os testes ficam em `tests/` e rodam no GitHub Actions a cada push e pull request.

Os testes com serviços reais só rodam com as variáveis de ambiente do serviço:
`MUCRM_TEST_MYSQL_*`, `MUCRM_TEST_PGSQL_*`, `MUCRM_TEST_SQLSRV_*` e `MUCRM_TEST_DBLIB_*`
(`DSN`, `USER`, `PASS`), `MUCRM_TEST_REDIS_*` (`HOST`, `PORT`) e `MUCRM_TEST_S3_*`. O
[ci.yml](.github/workflows/ci.yml) mostra todas preenchidas. Use serviços descartáveis: os
testes criam e apagam bancos `mucrm_t_*`.

## Documentação

A documentação completa está disponível em [mucrm.com.br/docs](https://mucrm.com.br/docs).

## Versões e segurança

O framework segue o [versionamento semântico](https://semver.org/lang/pt-BR/): `3.3 → 3.4`
nunca quebra o projeto, e mudanças que quebram só entram em versão maior (4.0). Quando
sair uma versão maior, a anterior recebe correções de segurança por 12 meses.

Achou uma falha de segurança? Não abra issue pública: veja como reportar no
[SECURITY.md](SECURITY.md).

## Licença

O MUCRM Framework é um software de código aberto distribuído sob a [licença MIT](LICENSE).
