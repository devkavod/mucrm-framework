# Changelog

Todas as mudanças relevantes do MUCRM Framework são registradas aqui.

O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o projeto
adota o [Versionamento Semântico](https://semver.org/lang/pt-BR/).

## [3.22.0] - 2026-12-12

### Adicionado

- `join_raw($tabela, $on, $bindings)` e `left_join_raw(...)`: a tabela continua
  escapada e a condição ON entra literal, com `?` e bindings. `join()` e
  `left_join()` aceitam `raw()` na tabela ou em qualquer lado da comparação.
  Bindings seguem a ordem do SQL: SELECT → JOIN → WHERE (também em `count()`,
  `exists()` e na paginação ROW_NUMBER do SQL Server).
- `COLLATE` em identificadores: `'employees.name COLLATE DATABASE_DEFAULT'` gera
  `[employees].[name] COLLATE DATABASE_DEFAULT` em JOIN, SELECT, WHERE, GROUP BY e
  ORDER BY (antes saía `[employees].[nameCOLLATEDATABASE_DEFAULT]`). Nome da
  collation validado; no PostgreSQL vai entre aspas.
- `str::is_uuid()`.
- `image` lê e grava BMP: `->bmp()` gera bitmap de 24 bits sem compressão (fundo
  transparente vira branco), para sistemas legados que só aceitam BMP.
- PDO_DBLIB: `system.database.dblib.connection.charset` (padrão `UTF-8`, `''` deixa
  o freetds.conf decidir) e `version` (versão TDS, opcional) no DSN.

### Corrigido

- PDO_DBLIB devolvia `UNIQUEIDENTIFIER` como 16 bytes crus (ordem interna do SQL
  Server), que não funcionavam de volta como parâmetro. A conexão liga
  `ATTR_STRINGIFY_UNIQUEIDENTIFIER` e o UUID vem como texto, igual ao pdo_sqlsrv.
- PDO_DBLIB sem timeout: passa a usar `query_timeout_seconds` (login e consultas).
- Cache de memória do model com chave UUID: `find('abc…')` e o mesmo registro lido
  do banco como `'ABC…'` usavam entradas diferentes e `find()` podia devolver dado
  já alterado ou excluído.
- `exists()` com JOIN: a PK sai qualificada com a tabela (antes, coluna ambígua).

### Removido

- `uploaded_file::store_as_guild_mark_bmp()`: era regra de um jogo específico e não
  pertence ao framework. O equivalente genérico é
  `$file->image()->cover(16, 12)->bmp()->save($caminho)`.

## [3.21.0] - 2026-12-12

### Alterado

- CSP nativo em `security_headers`: **desativado por padrão**. Não envia
  `Content-Security-Policy` sem opt-in. Configuração em
  `security.headers.csp` com `enabled`, `mode` (`enforce` | `report-only` |
  `disabled`) e `policy`. Validação rejeita policy vazia e injeção CRLF.
  Política padrão restritiva (sem `unsafe-inline` / `unsafe-eval`) só entra
  quando o CSP está ativo e `policy` é null. Strings legadas em
  `security.headers.csp` continuam válidas como enforce.

## [3.20.0] - 2026-12-12

### Adicionado

- Provedor OIDC (`oidc_provider`, `jwt`, `auth::login_from_oidc`) e segundo
  fator TOTP (`totp`, `two_factor`). Conta com 2FA ligado não recebe sessão
  só com a senha — só após `two_factor::confirm`.

## [3.19.0] - 2026-12-12

### Adicionado

- Notificações com canais: `notification`, `notifier::send` / `notifiable`,
  canais `mail`, `database` e `webhook`. Falha num canal não cancela os outros.

## [3.18.0] - 2026-12-12

### Adicionado

- Spans no kernel (`http.request`), PDO (`db.query`), worker (`queue.job`)
  e cURL (`http.client`), com propagação `traceparent`. Sem exportador,
  os ganchos não fazem nada. `tracer::set_exporter()` / `array_exporter`.

## [3.17.0] - 2026-12-12

### Adicionado

- Fakes em `engine/testing`: `mail_fake`, `queue_fake`, `cache_fake` e
  `clock_fake` (além do `http_fake` da 3.6.0). Relógio do motor (`clock`)
  usado pelo cron e pela trava do scheduler.

## [3.16.0] - 2026-12-12

### Adicionado

- Flags no container: `app('flag')` e o helper `flag('nome'[, $chave])`.
  Ligado/desligado ou fração estável; override no store sem reiniciar.

## [3.15.0] - 2026-12-12

### Adicionado

- Cadeia na fila: `queue::chain([$a, $b, $c])->dispatch()` — o próximo job só
  é enfileirado após sucesso; falha definitiva interrompe o resto.
- Lote na fila: `queue::batch([...])->name('import')->dispatch()` — progresso
  em `batch::find($id)` (`finished`, `failed`, `pending`, `closed`, `progress`).

## [3.14.1] - 2026-12-12

### Corrigido

- `cache:clear` apaga `*.cache` / `*.php` também nas subpastas de namespace
  (`storage/framework/cache/{namespace}/`), não só na raiz do cache.

## [3.14.0] - 2026-12-12

### Adicionado

- Outbox da fila: `queue::push` dentro de `DB::transaction()` no driver
  database entra na mesma transação PDO (rollback apaga o job). No Redis,
  o push só roda depois do commit (`connection::after_commit`).

## [3.13.0] - 2026-12-12

### Adicionado

- Middleware de idempotência (`Idempotency-Key`) no kernel, para
  POST/PUT/PATCH/DELETE. A primeira resposta fica no store do cache;
  a repetição idêntica devolve o mesmo status e corpo. Pedido em
  andamento → 409; mesma chave com corpo diferente → 422.

## [3.12.0] - 2026-12-12

### Adicionado

- Trava do scheduler: `scheduler_lock` no store do cache. Dois
  `cron:run` no mesmo minuto só enfileiram a tarefa uma vez. A chave
  expira sozinha (~55s). Com Redis, a trava vale entre máquinas.

## [3.11.0] - 2026-12-12

### Adicionado

- Drivers de estado: cache (`file`|`redis`), sessão (`native`|`redis`),
  fila (`database`|`redis`) e rate limit no store do cache. Cliente via
  `ext-redis` (suggest). Config: `system.cache`, `system.session`,
  `system.queue`, `system.redis`.
- `php mucrm docker`: publica e sobe Redis + o banco de
  `system.database.default`; o PHP continua na máquina.

## [3.10.0] - 2026-12-12

### Adicionado

- Tradutor do motor em `engine/support/translator`: catálogo por locale,
  fallback e plural. Helpers `__()`, `trans()` e `trans_choice()`. Validação
  e páginas de erro HTTP passam a pedir chave (`validation.*`, `errors.*`).
  Padrão `pt_BR`; `en` incluso. O app sobrescreve em `lang/{locale}/`.
  Config: `system.locale` e `system.fallback_locale`.

## [3.9.0] - 2026-12-12

### Adicionado

- Schema Builder no PostgreSQL: a mesma blueprint que já roda em MySQL e
  SQL Server passa a gerar DDL em `pgsql` (`BIGSERIAL`, aspas duplas,
  `gen_random_uuid()`, `stored_as` → `GENERATED ... STORED`). Índices e FKs
  saem em statements separados. O que o PG não faz (`virtual_as`, `set`,
  `after`/`first`, `use_current_on_update`, `fullText`) gera erro explícito.
  `has_table` / `has_column` / `get_columns` consultam o schema atual.

## [3.8.0] - 2026-12-12

### Adicionado

- Conexão de leitura e de escrita. Sem réplica, o comportamento é o de
  sempre (um PDO só). Com `system.database.{driver}.read`, SELECT fora de
  transação vai para a réplica; INSERT/UPDATE/DELETE e tudo dentro de
  `DB::transaction()` vão para o primário. `getPdo()` / `pdo()` continuam
  no primário; `getReadPdo()` devolve a réplica.

## [3.7.0] - 2026-12-12

### Adicionado

- Contexto da requisição no kernel: um `request_id` nasce em
  `handle_request` (ou reaproveita `X-Request-ID` / `X-Correlation-ID`) e
  acompanha o ciclo. O log inclui o ID sozinho. A fila grava o ID no payload
  do job e o worker restaura o contexto antes do `handle()`. O cliente HTTP
  envia `X-Request-ID` na saída. Helper `request_id()`.

## [3.6.0] - 2026-12-12

### Adicionado

- Cliente HTTP: `timeout()`, `connect_timeout()` e `retry()` no `pending_request`
  e no `http::`. Sem resposta no prazo, a chamada estoura. Falha transitória
  (cURL, 408, 429, 5xx selecionados) repete só as vezes pedidas, com espera crescente.
- `MUCRM\engine\testing\http_fake`: intercepta get/post/put/delete sem rede.
  `http_fake::fake()`, `assert_sent()`, `assert_sent_count()` e `clear()`.

## [3.5.2] - 2026-12-12

### Adicionado

- Cabeçalhos de segurança em toda resposta HTML: CSP (com `frame-ancestors`),
  HSTS só em HTTPS e `X-Content-Type-Options: nosniff`. JSON e API não recebem
  a CSP de página. O middleware `security.headers` já entra no kernel.
- `php mucrm publish:security` cria `config/security.php` para afrouxar a
  política (CDN, analytics). Em `system.debug`, a CSP padrão libera o Vite em
  `localhost:5173`.

## [3.5.1] - 2026-12-12

### Adicionado

- `res()->info('Texto')` grava o flash `info`, no mesmo contrato de `success()`,
  `error()` e `warning()`. Em página Inertia o valor chega em `page.flash.info`.

## [3.5.0] - 2026-12-12

### Alterado

- A primeira visita de uma página Inertia não publica mais a lista de rotas.
  Antes, o HTML abria com um script no `<head>` contendo cada rota nomeada.
  Quem olhava o código da página via essa lista ao lado das props. Agora o
  `<script data-page>` leva só o que a página precisa: componente, props, url
  e versão. O `npm run dev` e o `npm run build` leem as rotas e colocam no
  JavaScript do Vite. O `to()` continua montando os links a partir daí.
  Uma root view antiga que ainda chame `js_routes()` também não imprime a lista.
- O `config/inertia.php` perdeu três chaves que não tinham mais função.
  `routes` só escolhia o que ia para o HTML. `version` servia para cravar uma
  versão na mão; a versão dos assets passa a ser sempre o hash do
  `manifest.json` do build atual. `history` pedia para criptografar o estado
  do botão voltar e vinha desligada. Quando uma resposta precisar disso,
  `encrypt_history()` continua disponível. `clear_history()` também permanece.

## [3.4.2] - 2026-12-11

### Corrigido

- Índice filtrado no SQL Server quando a tabela já existia com `ANSI_NULLS` desligado.
  A opção fica gravada na tabela na criação; um `SET` posterior não muda isso, e o
  `CREATE INDEX ... WHERE` falha (como em `mucrm_forum_members`). A conexão recria a
  tabela na sessão atual, com os dados, a chave, os índices e as chaves estrangeiras,
  e executa o índice de novo.

## [3.4.1] - 2026-12-11

### Corrigido

- Conexão `sqlsrv`: ao abrir o PDO, a sessão liga `ANSI_NULLS`, `QUOTED_IDENTIFIER`,
  `ANSI_PADDING`, `ANSI_WARNINGS`, `ARITHABORT` e `CONCAT_NULL_YIELDS_NULL`, e desliga
  `NUMERIC_ROUNDABORT`. O SQL Server exige essas opções na mesma sessão que cria a
  tabela e o índice. Sem elas, a migration `create_mucrm_jobs_table` falha ao criar o
  índice filtrado de `queue_jobs` (`ANSI_NULLS` desligado). MySQL, PostgreSQL e dblib
  não recebem esses comandos. Cada conexão nova aplica as opções de novo, antes de
  qualquer migration.

## [3.4.0] - 2026-12-08

### Adicionado

- `php mucrm about`: versão, ambiente, debug, tema, stack, banco (e se ele conecta), cache,
  modo manutenção, disco de upload, pastas graváveis e o `.env` (`APP_KEY` e as chaves do
  `.env.example` que faltam). Termina com a lista do que precisa de atenção.
- Rota de saúde `GET /up`: `200` com o site e o banco no ar, `503` quando o banco não
  responde. Não deixa sessão. Uma rota `/up` do projeto vale no lugar dela.
- `php mucrm permission:list [--name=loja.*]`: as permissões com o nome completo, o que
  cada uma recebe e o arquivo que a define (e qual regra de módulo o app substituiu).
- `make:module` cria também o `permissions.php` do módulo, com exemplos comentados.
- `storage_url()` no JavaScript (`@mucrm/asset` e no template Vue): a URL de um arquivo
  enviado sai do disco padrão (`public/uploads`, Cloudflare R2, S3), como o `storage_url()` do
  PHP. A página recebe só o caminho do banco; trocar de disco não muda nenhuma página.
  `window.MUCRM.assets.storage` traz a raiz pública do disco.
- `storage::base_url()`: a raiz pública de um disco ('' quando ele não é público).
- O `about` mostra a URL dos uploads e avisa quando um bucket do R2 está sem `AWS_URL`.

### Alterado

- As permissões de `app/modules/{módulo}/permissions.php` ganham o prefixo do módulo:
  `'product.edit'` no módulo `loja` é `loja.product.edit` em `can()`, no `can:` da rota e no
  `props.can`. Um nome que já começa com o módulo fica como está. Dois módulos não trocam mais
  a regra um do outro; o `app/permissions.php` substitui a de um módulo pelo nome completo.
- O `'*'` de um módulo roda só antes das permissões dele (depois do `'*'` do app).

## [3.3.0] - 2026-12-08

### Adicionado

- Arquivo `.env` e o helper `env()`: `'host' => env('DB_HOST', '127.0.0.1')` nos arquivos de
  `config/`. O `.env` fica na raiz, fora do Git, e guarda o que muda de uma máquina para
  outra (banco, senhas, debug). No deploy por releases ele é compartilhado, então um release
  novo já sobe configurado. Uma variável do ambiente do servidor vale mais que a do `.env`;
  `true`, `false`, `null` e `empty` viram os valores do PHP. Sem `.env`, `env()` devolve o
  padrão e tudo funciona como antes.
- `key:generate` grava a `APP_KEY` no `.env` quando o `config/system.php` lê a chave de lá
  (`'app_key' => env('APP_KEY', '')`). Uma chave já preenchida continua intocada.
- O `config/storage.php` do `publish:storage` lê o disco padrão (`FILESYSTEM_DISK`) e as
  chaves do S3 (`AWS_*`) do `.env`, com os discos `public`, `private` e `s3` prontos. Com o
  `.env` vazio, continua gravando em `public/uploads`.

### Alterado

- `config_write` (painéis de configuração) recusa regravar um arquivo de `config/` que usa
  `env()`: a regravação trocaria cada `env('...')` pelo valor atual e levaria senhas do
  `.env` para o arquivo. Mude esses valores no `.env`.

## [3.2.1] - 2026-12-08

### Corrigido

- `php mucrm serve` entrega pastas de `public/` que têm `index.php` (ex.: `public/install`),
  como o `.htaccess` faz no Apache. Antes elas iam para o app e davam 404.

## [3.2.0] - 2026-12-08

### Adicionado

- `php mucrm publish:storage`, `publish:auth` e `publish:permissions`: criam o
  `config/storage.php`, o `config/auth.php` e o `app/permissions.php` com os valores padrão
  e comentários explicando cada opção. Sem esses arquivos tudo funciona igual; publicar
  não muda o comportamento. Nunca sobrescrevem um arquivo existente.

## [3.1.1] - 2026-12-08

### Corrigido

- `make:auth` em `routes/web.php` com quebra de linha do Windows (CRLF): o `use` do
  `auth_handler` agora entra depois do último `use`, e não logo após o `<?php`, e as rotas
  novas não ganham mais `\r\r\n`.
- Base da URL no Linux quando o `SCRIPT_NAME` vem com barras invertidas
  (`\loja\index.php` agora resulta em `/loja`).
- CI: as extensões `gd`, `exif` e `fileinfo` foram instaladas, e os testes de upload deixam
  de acessar propriedade não inicializada quando o GD está ausente.

## [3.1.0] - 2026-12-08

### Adicionado

- Permissões em um arquivo só: `app/permissions.php` devolve `'nome' => fn ($user, ...) => bool`
  (e cada módulo pode ter o seu `permissions.php`). Sem classes de policy.
  - `can('product.edit', $product)` e `cannot(...)` em qualquer lugar (handler, view, data object).
  - Middleware `can:` pronto, sem criar arquivo: `->middleware('can:admin.access')`.
    Sem permissão: 403 (JSON `{ message }` em API).
  - A chave `'*'` roda antes de todas (ex.: super admin). Visitante só passa em permissão
    com usuário anulável: `fn (?user $user) => true`.
  - No Inertia, toda página recebe `props.can` com as permissões que dependem só do usuário.
- Validação nos data objects: `rules()`, `messages()` e `authorize()` no mesmo `make:data`
  que formata a saída. `product::create(product_data::validate())` valida a requisição e
  devolve só os campos das regras; `product_data::validate($product)` na edição (`$this->id`
  dentro de `rules()` é o do produto). `authorize()` falso responde 403. `to_array()` deixou
  de ser obrigatório.
- Upload e imagens:
  - `$file->image()->resize(1200)->webp()->put('products')` (GD): `resize` mantém a proporção
    e nunca aumenta, `cover(400, 400)` corta no centro, `webp()`/`jpg()`/`png()` convertem e
    a rotação das fotos de celular (EXIF) é aplicada.
  - `$file->put('manuals')` grava outros arquivos com nome aleatório; a extensão vem do
    conteúdo real e tipos perigosos (php, html, svg, js) são recusados.
  - `request()->files('images')` lê campos múltiplos (`images[]`).
  - `storage::put/get/exists/delete/url` e o helper `storage_url($path)`. Sem configuração,
    grava em `public/uploads` (funciona em hospedagem compartilhada, sem symlink). Com
    `config/storage.php`, grava em S3 (AWS, Cloudflare R2, DigitalOcean Spaces, MinIO), sem SDK.
- `php mucrm make:auth`: login, cadastro e sair (`/entrar`, `/cadastro`, `/sair`) na stack do
  projeto, com `login_data`/`register_data` e limite de 5 tentativas de login por minuto.
- Middleware por rota: `uri::get(...)->middleware('auth:user', 'can:reports.view')`.
- Middleware com parâmetros: `'alias:a,b'` chama `handle('a', 'b')`.
- `url_manager::has_route('login')`.
- Soft delete com a trait `soft_deletes` no model. `delete()` passa a marcar a coluna
  `deleted_at` em vez de apagar a linha, e as queries do model (incluindo `find()`, `count()`,
  `paginate()`, relações e `where_has()`) escondem os registros excluídos.
  - `product::with_deleted()` inclui os excluídos; `product::only_deleted()` retorna só a lixeira.
  - `$product->restore()` tira da lixeira; `$product->force_delete()` apaga de verdade;
    `$product->trashed()` diz se está excluído.
  - Na query: `->restore()` e `->force_delete()` em massa; `->destroy()` e `->update()` só
    afetam os registros não excluídos.
  - Eventos `restoring`/`restored`. Outro nome de coluna: `const DELETED_AT = 'removido_em';`.
  - Migration: `$table->soft_deletes()` cria `deleted_at` anulável (`drop_soft_deletes()` remove).

## [3.0.0] - 2026-12-08

A raiz do site passa a ser a pasta `public/`, como no Laravel. O domínio aponta para
`public/`, e `config/`, `vendor/`, `app/` e `composer.json` ficam fora do alcance do
navegador sem nenhuma regra de bloqueio. A configuração padrão de Laravel dos painéis de
VPS (nginx com `try_files $uri $uri/ /index.php?$query_string;`) funciona sem ajuste.

### Alterado

- A rota vem do caminho da URL (`REQUEST_URI`), não mais do parâmetro `?route=`. A pasta do
  site (instalação em subpasta) vem do `SCRIPT_NAME` do `public/index.php`; quando o
  `.htaccess` da raiz do projeto desvia tudo para `public/`, o `/public` não aparece nas URLs.
- `src()`, `asset()` e `vite()` geram URLs sem `/public`: `src('images/logo.png')` dá
  `https://site.com.br/images/logo.png`, e o build do Vite fica em `/build/...`.
  `resource()` aponta para `/assets/...`.
- `plugin_src()`, `plug_style()` e `plug_script()` geram `/modules/{módulo}/assets/...`
  (antes `/app/modules/{módulo}/views/assets/...`). Os arquivos continuam em
  `app/modules/{módulo}/views/assets`.

### Adicionado

- Os assets de temas (`/themes/{tema}/assets/...`) e de módulos (`/modules/{módulo}/assets/...`)
  são entregues pelo framework, só para extensões de asset e sem sair da pasta assets, com
  `ETag` e resposta 304. Um tema novo continua funcionando só de soltar a pasta em `themes/`.
- `php mucrm assets:publish`: copia esses assets para `public/themes` e `public/modules`,
  para o servidor web entregar direto em produção. `php mucrm assets:clear` apaga a cópia.
- `php mucrm serve [--host=] [--port=]`: servidor de desenvolvimento (servidor embutido do
  PHP servindo `public/`).
- `url_manager::base_path()` e `url_manager::request_path()`: a pasta do site na URL e o
  caminho da requisição atual.

### Removido

- O parâmetro `?route=`. As regras de servidor que preenchiam esse parâmetro (o `.htaccess`
  antigo da raiz e o `try_files ... /index.php?route=$uri&$args;` do nginx) não são mais
  necessárias.
## [2.7.0] - 2026-12-08

### Adicionado

- `php mucrm storage:prepare`: cria `storage/app`, `storage/framework/cache` e `storage/logs`
  se faltarem e aplica 775 nas pastas e 664 nos arquivos, só dentro de `storage` (nunca 777).
  Evita a falha ao criar `storage/framework/migrate.lock` em servidores Linux. O skeleton roda
  o comando no `composer create-project` e no `composer install`.

### Alterado

- As pastas que o engine cria dentro de `storage` (cache e logs) usam 0775 em vez de 0755.

## [2.6.2] - 2026-12-08

### Corrigido

- `slug()` (e `str::slugfy()`, `str()->slug()`) apagava os hífens e sublinhados em vez de
  tratá-los como separador: `slug('galaxy-s24')` virava `galaxys24`. Agora um slug pronto passa
  sem mudar, e `slug('nome_do_item')` dá `nome-do-item`, como no Laravel.

## [2.6.1] - 2026-12-08

### Alterado

- Descrição e keywords do `composer.json` (busca no Packagist).

## [2.6.0] - 2026-12-07

### Adicionado

- Seeders, como no Laravel. Ficam em `database/seeders` (namespace `MUCRM\database\seeders`,
  carregado pelo engine, sem mexer no `composer.json`) ou em `app/modules/{modulo}/seeders`.
  Estendem `MUCRM\engine\database\seeders\seeder`, gravam os dados em `run()` e chamam outros
  seeders com `$this->call([brand_seeder::class])`.
  - `php mucrm db:seed` roda o `database_seeder`; `--class=brand_seeder` roda só um (a classe
    completa para seeders de módulo). `--force` em produção.
  - `migrate`, `migrate:refresh` e `migrate:fresh` aceitam `--seed`.
  - `php mucrm make:seeder brand [--module=blog]` cria `brand_seeder.php`;
    `make:seeder database_seeder` cria o seeder principal.
- `abort(404)`: para a requisição com a página de erro do código, a mesma dos erros do engine.
- Páginas de erro no formato do Laravel: o layout `errors.minimal` e páginas que só chamam
  `layout('errors.minimal', ['title' => ..., 'code' => ..., 'message' => ...])`. Publicar só
  o layout (`php mucrm publish:view errors.minimal`) muda o visual de todas.
- `errors.4xx` e `errors.5xx`: usadas quando o código não tem página própria (401, 429, 502...).
- `php mucrm publish:view errors` copia todas as páginas de erro para o tema, mantendo as que
  o tema já tem.
- `config/inertia.php` ganhou `'shared'`: as props que toda página recebe, num lugar só
  (`'menu' => fn () => category::menu()`). O `publish:inertia vue|react` já cria o arquivo.
  `inertia()->share()` continua valendo e vence o config.
- `php mucrm make:handler Admin/Products --resource`: handler com index, create, store, edit,
  update e destroy, uma página por tela (`Index`, `Create` e `Edit`) e as rotas prontas para
  colar.
- O model do login pode ser trocado em `config/auth.php` (`'model' => ...`); sem isso, é
  `app/shared/models/user.php`.
### Alterado

- `routes.except` do `config/inertia.php` esconde as rotas só das páginas de outra área: com
  `'admin.*'`, a loja não recebe as rotas do painel, mas as páginas do painel recebem todas.
  A lista de rotas entra na versão do Inertia, então ir da loja para o painel por um `<Link>`
  recarrega a página inteira com as rotas certas.

- As tabelas do framework perderam o prefixo `mucrm_`: `migration_history`, `queue_jobs`,
  `queue_failed_jobs` e `api_tokens`. O primeiro `php mucrm migrate` depois da atualização
  renomeia as antigas (`mucrm_migrations`, `mucrm_jobs`, `mucrm_failed_jobs`,
  `mucrm_api_tokens`) sozinho. Nos projetos, troque o nome da tabela dentro das migrations
  `create_mucrm_jobs_table`, `create_mucrm_failed_jobs_table` e `create_mucrm_api_tokens_table`.
- O layout das páginas Inertia fica na própria página (`defineOptions({ layout: AppLayout })`
  no Vue, `Pagina.layout = ...` no React), não mais no `app.js`. O `make:page` e o
  `make:handler` já geram a página assim.
- Um arquivo de config com `fn () => ...` fica fora do `cache:compile` e continua sendo lido
  de `config/` (antes, quebrava o cache).
- `migrate:fresh` apaga todas as tabelas que as migrations criaram, com qualquer nome. Cada
  migration anota em `migration_history` (coluna nova `created_tables`, criada sozinha) as
  tabelas que surgiram no banco enquanto ela rodava. Uma
  tabela que já existia antes (ex.: do servidor do jogo, num `create_if_not_exists`) não é
  anotada e nunca é apagada. Migrations registradas antes da coluna seguem a regra antiga
  (tabelas de `schema::create()` e as `mucrm_*`) até um `migrate:refresh`.
- `layout()` chamado dentro da view envolve a própria view, como o `@extends` do Blade, e vale
  mais que o layout do handler. As variáveis passadas no `layout()` chegam ao layout e valem
  mais que as que a view recebeu. Um componente incluído com `view()` não pega o layout da view
  de fora, e um layout pode chamar `layout()` para ter o seu.
- Com debug ligado, o erro 500 mostra a tela de depuração do engine (`exception.mucrm.php`),
  mesmo que o tema tenha `errors/500`. A página 500 do tema não precisa mais tratar o debug.
- Se a página de erro do tema falhar, as views `errors.*` vêm todas do engine, inclusive o
  layout `errors.minimal`.

### Corrigido

- O HTML simples, mostrado quando até a página de erro do engine falha, só mostra a mensagem,
  o arquivo e a linha do erro com debug ligado.
- A resposta 419 do `http\web\dispatcher` usa a página `errors.419` do tema, como o resto.
- `auth::attempt()` e `auth()` procuravam o usuário em `MUCRM\modules\account\models\user`,
  que o skeleton não tem: agora usam `app/shared/models/user.php`, o model que o skeleton traz.

## [2.5.3] - 2026-12-07

### Corrigido

- `array_first()` e `array_last()` têm a assinatura das funções nativas do PHP 8.5 (só o
  array) e dão o mesmo resultado em qualquer versão. Antes, com o PHP 8.5 ou com o
  `symfony/polyfill-php85` (que o Composer instala no PHP 8.4) o callback era ignorado sem
  aviso. Para filtrar com callback: `collect($itens)->first($callback)`.
- Os geradores `make:*` gravam sempre com quebras de linha LF, mesmo com o framework num
  checkout em CRLF. O `publish:view` continua copiando a view exatamente como ela é.
- CI verde no Windows e no PHP 8.4.

## [2.5.2] - 2026-12-07

### Corrigido

- `slug()` e `str::slugfy()` funcionam sem a extensão intl (comum em hospedagem
  compartilhada): os acentos latinos viram ASCII por uma tabela própria. Com intl, nada muda.

## [2.5.1] - 2026-12-07

### Corrigido

- Na stack php, as views voltam para a raiz do tema: `make:handler`, `make:page`,
  `make:module` e `publish:view` criam `themes/{tema}/home.mucrm.php`,
  `themes/{tema}/modules/blog/home.mucrm.php`, `themes/{tema}/errors/404.mucrm.php` e, nos
  módulos, `app/modules/blog/views/home.mucrm.php`. Só as stacks vue e react usam pasta
  própria (`vue/`, `react/`).
- A raiz do tema e `views/` do módulo são procuradas antes da pasta `php/`. As pastas `php/`
  das versões 2.3 a 2.5 continuam sendo lidas, e os geradores não criam uma view na raiz se a
  mesma view já existir na pasta `php/`.

## [2.5.0] - 2026-12-07

### Adicionado

- Migrations de módulo: o `migrate` (e `rollback`, `status`, `refresh`, `fresh`) lê
  `database/migrations` e `app/modules/*/migrations` juntos, na ordem da data do nome do
  arquivo. Com `--path=`, só a pasta informada. Duas migrations com o mesmo nome em pastas
  diferentes são um erro.
- `php mucrm make:migration --create=posts --module=blog` grava em
  `app/modules/blog/migrations`.
- Modo manutenção: `php mucrm down` faz o site responder 503 antes do roteador (JSON em
  `/api` e com `Accept: application/json`) e `php mucrm up` volta ao ar. `down --secret`
  (ou `--secret=valor`) libera o acesso a quem abrir `/{segredo}`, por um cookie de 12 horas;
  `down --retry=60` manda `Retry-After`. Em manutenção, `cron:run` e `jobs:run` não executam
  nada e os jobs esperam na fila.
- Página `errors.503` do engine, que o tema pode sobrescrever
  (`php mucrm publish:view errors.503`).

### Alterado

- `make:model --module=blog -m` (e `make:model modules/blog post -m`) grava a migration em
  `app/modules/blog/migrations`, não mais em `database/migrations`.

## [2.4.0] - 2026-12-07

### Adicionado

- `php mucrm key:generate`: grava uma `app_key` aleatória em `config/system.php` quando ela
  está vazia. Uma chave já definida nunca é trocada (ela assina os jobs da fila); para gerar
  outra, apague o valor e rode de novo. `key:generate --show` só mostra uma chave. Não precisa
  do banco.
- `php mucrm make:module blog`: cria o módulo em `app/modules/blog` com `routes.php`, o
  handler `home_handler` e a view (ou página Inertia) da stack. A rota `/blog` já responde,
  com o nome `blog.home`. Não sobrescreve nada.
- `php mucrm publish:view blog.home`: copia uma view para o tema ativo, onde ela prevalece
  sobre a original. Aceita views de módulo (`blog.home`), páginas Inertia de módulo
  (`blog::posts/Show`), páginas do engine (`errors.404`, `pagination.default`) e views do tema
  `default` quando outro tema está ativo. Nunca sobrescreve uma cópia existente.
- `php mucrm route:list [--name=] [--method=] [--path=]`: lista as rotas com método, URI, nome,
  handler e middlewares. Os filtros aceitam `*`.
- `--module=` em `make:model`, `make:job`, `make:data` e `make:middleware`: o arquivo vai para
  `app/modules/{modulo}/models`, `jobs`, `data` ou `middlewares`, com o namespace do módulo.
- Jobs de `app/modules/*/jobs` entram no agendador e middlewares de
  `app/modules/*/middlewares` ganham alias automático, como os de `app/shared/jobs` e
  `app/http/middlewares`.

### Alterado

- As páginas de erro do tema (`themes/{tema}/php/errors/404.mucrm.php`) prevalecem sobre as do
  engine. Se a view do tema falhar, o engine usa a página padrão.

## [2.3.0] - 2026-12-07

### Adicionado

- Stacks: `'stack' => 'php'` (padrão), `'vue'` ou `'react'` em `config/system.php`. Sem a
  chave, a stack é deduzida da entrada JavaScript do tema (`vue/app.js`, `react/app.jsx`) e,
  sem entrada, é `php`. Com `vue` ou `react`, `vite()` só considera a entrada dessa stack.
- Views da stack php em `themes/{tema}/php/` e `app/modules/{modulo}/views/php/`, procuradas
  antes da raiz do tema e de `views/`, que continuam valendo. A view de módulo no tema
  (`themes/{tema}/php/modules/{modulo}/` ou `themes/{tema}/modules/{modulo}/`) continua
  prevalecendo sobre a do módulo.
- `php mucrm publish:inertia vue|react`: publica o Inertia no tema ativo (root view, entrada,
  layout, página `Welcome`, `vite.config.js`, `jsconfig.json`) e grava a stack no
  `config/system.php`. Funciona em projeto existente. `publish:inertia --config` gera o
  `config/inertia.php`.
- `php mucrm make:page Admin/UserProfile [--module=blog]`: cria a view (stack php,
  `admin/user_profile.mucrm.php`) ou a página Inertia (`admin/UserProfile.vue` / `.jsx`, ou
  `.tsx` com `app.tsx`) na stack do projeto.
- Tipos TypeScript (`.d.ts`) de `@mucrm/url`, `@mucrm/asset`, `@mucrm/inertia`, `@mucrm/vue`
  e do plugin do Vite. No Vue, `to()`, `src()` e os outros helpers ganham autocomplete e
  checagem nos templates.
- Trait `inertia_assertions` para testes: `assert_inertia($response, 'servers/Show',
  ['server.name' => 'Flame'])`, `assert_inertia_has()`, `assert_inertia_missing()` e
  `inertia_page()` (simula partial reloads).
- Testes do runtime JavaScript com `node:test` (`composer test:js`), também no CI.

### Alterado

- `make:handler Home` cria o handler e também a view (ou página) da stack:
  `app/http/home_handler.php` + `themes/default/php/home.mucrm.php`. `make:handler
  Admin/Dashboard` mantém as pastas (`app/http/admin/dashboard_handler.php`, antes
  `admin_dashboard_handler.php`) e `--module=blog` gera em `app/modules/blog/`. As formas
  `make:handler web/user profile` e `make:handler modules/finance/admin entry` continuam.
- O handler gerado só declara o layout do painel (`panels.admin._layouts.app`) quando o
  projeto tem `themes/panels/admin/_layouts`; os demais usam o layout do handler base.
- Os geradores (`make:*`) e o `publish:inertia` conferem todos os arquivos antes de gravar:
  se algum já existir, nada é criado nem alterado e o comando lista os que existem.
  `make:model -m` cria o model e a migration juntos ou nenhum dos dois.
- `inertia:install` e `inertia:publish` viram apelidos de `publish:inertia`. Sem `--force`
  e sem `--theme=` (o tema é o ativo); o `package.json`, o `.gitignore` e o handler da home
  não são mais alterados: o comando mostra o que falta.

## [2.2.0] - 2026-12-07

### Alterado

- No JavaScript, `route()` passa a se chamar `to()`, igual ao PHP: `to('servers.show', { slug })`,
  `to.current('admin.*')`, `to.has()`, `to.params()`. O módulo `@mucrm/route` vira `@mucrm/url`
  e, no Vue, o helper global do template é `to`. Troque `route(` por `to(` e
  `@mucrm/route` por `@mucrm/url`.
- `to()` do PHP vira a URL em JSON (props do Inertia, respostas de API), não um objeto.
- O `route()` do PHP continua como apelido de `to()`, só por compatibilidade.
- Inertia sem middleware para registrar. Toda página já recebe `errors`, `auth` (um item
  por guard logado: `auth.user`, `auth.admin`...) e `app.name`; root view e versão dos
  assets vêm de `config/inertia.php` (`root_view`, `version`). A checagem de versão (409)
  acontece ao enviar a página.
- `inertia()->share()` funciona de qualquer lugar (bootstrap, `routes.php` de módulo,
  handler, middleware de um grupo de rotas). Chave com ponto entra dentro de outra prop
  (`share('auth.permissions', ...)`); `inertia()->forget()` tira uma prop, inclusive as padrão.
- `inertia:install` não gera mais `handle_inertia_requests`, não altera `bootstrap/app.php`
  e não cria `config/inertia.php`: sem o arquivo, valem os padrões (root view `app`, versão
  pelo hash do manifest, todas as rotas no JavaScript).
- `inertia\middleware` passa a ser opcional. Middlewares criados pela 2.1.0 continuam
  funcionando sem mudança.
- Tema novo é só uma pasta. `vite()` sem argumento carrega a entrada do tema ativo
  (`themes/{tema}/vue/app.js` ou `react/app.jsx`, com o default como fallback), e o plugin
  `mucrm()` sem `input` compila a entrada de cada pasta em `themes/`. O alias `@` aponta
  para a pasta do tema de quem importa. Chamadas com o caminho explícito continuam valendo.
- `inertia:install` gera a root view com `vite()` e o `vite.config.js` com `mucrm()`.

### Adicionado

- `auth::guards()`: guards com login na sessão.
- `php mucrm inertia:publish --config`: gera o `config/inertia.php` para quem precisa mudar
  algum padrão.
- Root view padrão do framework: sem `app.mucrm.php` no tema ativo nem no default, vale a
  do framework
  (description, título, rotas, assets e `inertia_root()`).

## [2.1.0] - 2026-12-07

### Adicionado

- Inertia no servidor (protocolo v3, para `@inertiajs/vue3` e `@inertiajs/react` 3.x):
  `inertia('Pagina', $props)`, props `defer`, `optional`, `always`, `merge` e `deep_merge`,
  partial reloads, error bags, `page.flash` (inclui `res()->success()/error()`),
  `clear_history()`, `encrypt_history` e `inertia_location()`.
- `inertia\middleware`: base do middleware do app, com `share()`, `version()` e
  `$root_view`; numa versão de assets diferente responde 409 para o cliente recarregar.
- `kernel::middleware([...])`: middlewares globais, executados antes dos da rota.
- `http\responsable`: o router envia qualquer objeto `responsable` devolvido pelo handler.
- `vite()`: tags do dev server (`public/hot`, com React Refresh para `.jsx/.tsx`) ou do
  `public/build/manifest.json`, com CSS dos chunks importados e `modulepreload`.
- `js_routes()`: rotas nomeadas e URLs de assets para o JavaScript, filtráveis em
  `config/inertia.php` (`routes.only` / `routes.except`).
- Runtime JavaScript em `resources/js`: `route()` (com `route.current()` e `route.has()`),
  `src()`, `theme_src()`, `plugin_src()`, `resolvePage()`, plugin Vue e o plugin do Vite.
- `php mucrm inertia:install vue|react`: root view, app do tema, layout, página `Welcome`,
  middleware, `config/inertia.php`, `vite.config.js` e `package.json`. Não precisa de banco.

### Alterado

- Numa visita Inertia, `request::expects_json()` é falso (erros de validação voltam por
  redirect, em `props.errors`), e redirects depois de PUT/PATCH/DELETE saem com 303.
- A conexão com o banco abre no primeiro uso (`container::factory('db', ...)`), e não mais
  no boot: páginas e comandos que não consultam o banco funcionam com o banco fora do ar.
- `eloquent\container::factory()`: serviço criado só no primeiro `get()`.

### Corrigido

- Status HTTP enviados com a descrição (`http\status::send()`): no Apache o 419 do CSRF
  chegava como 500, porque ele troca por 500 os códigos que não conhece.
- `vite()`: um `public/hot` deixado por um dev server encerrado à força é descartado (se a
  porta local não responde), e as páginas voltam a usar o build.

## [2.0.0] - 2026-12-05

### Removido

- Camada de licença: `support\session_features`, `support\session_provider`, os helpers
  `authorize_plugin()` e `has_plugin()` e a tela `interval/views/license.mucrm.php`. O
  framework não tem mais módulos bloqueáveis por licença.
- Fila: `system.license.master_key` deixa de ser aceita como chave de assinatura dos jobs;
  a chave é sempre `system.app_key`.
- Facade `support\facades\resource`, obsoleta desde a 1.0.0. O helper `resource()` (URL de
  arquivos em `public/assets/`) continua.

### Alterado

- `engine/autoload.php` passa a ser carregado pelo próprio Composer (`files` do pacote) e
  acha a raiz da aplicação pelo Composer, também com o engine em `vendor/`. As constantes
  `MUCRM_ROOT`, `MUCRM_BASE_PATH` e `MUCRM_APP_PATH` ficam disponíveis sem nenhum arquivo no
  projeto: o `app/autoload.php` da aplicação pode ser apagado (e retirado do `files` do
  `composer.json` dela).

### Adicionado

- Testes do query builder, do ORM e dos helpers, que antes ficavam no MUCRM Core V5.

### Atenção ao atualizar projetos existentes

- **Chave da fila**: em `config/system.php`, troque `'license' => ['master_key' => '...']` por
  `'app_key' => '...'` com o **mesmo valor** antes de atualizar. Sem `app_key`, `dispatch()`
  lança exceção; com outro valor, os jobs já enfileirados são recusados pela assinatura.
- **`authorize_plugin()` / `has_plugin()`**: remova as chamadas; todos os módulos ficam liberados.

## [1.0.1] - 2026-12-05

### Corrigido

- Fila: o worker lia o número de tentativas antes de incrementá-lo e executava cada job uma
  vez a mais do que `$tries`. Na 1.0.0, um job com os padrões rodava 4 vezes e a primeira
  espera usava o último item de `$backoff` (120 s); agora roda 3 vezes, esperando 10 s e
  30 s. Um job com `$tries = 1` passa a rodar uma única vez.
- SQL Server: `unique()` em coluna `nullable()` gera índice filtrado
  (`WHERE coluna IS NOT NULL`), como já acontece no MySQL e no PostgreSQL. Antes o índice
  aceitava um único NULL: na fila, em que jobs comuns têm `signature` NULL, só um job podia
  ficar pendente e os seguintes eram recusados sem erro (`dispatch()` devolvia `false`).
- MariaDB anterior à 10.6 (como o do XAMPP) e MySQL anterior ao 8.0.1: o worker falhava ao
  buscar jobs, porque esses servidores não têm `SKIP LOCKED`. A conexão agora verifica a
  versão do servidor e, sem suporte, usa só `FOR UPDATE`: workers simultâneos esperam um
  pelo outro em vez de pular o job reservado. Novo: `mysql_grammar::supports_skip_locked()`.
- MySQL/MariaDB: colunas calculadas (`stored_as()` / `virtual_as()`) saem sem `NULL` /
  `NOT NULL`, que o MariaDB recusa nelas; antes a migration falhava no MariaDB.

### Atenção ao atualizar projetos existentes

- **SQL Server, bancos já criados**: o índice de `mucrm_jobs.signature` (e de outras colunas
  nullable com `unique()`) continua sem filtro até ser recriado; só tabelas novas saem certas.
  Troque o índice antigo pelo filtrado com uma migration do projeto.

## [1.0.0] - 2026-12-05

Primeira versão publicada como pacote Composer (`devkavod/mucrm-framework`). O engine
funciona tanto instalado em `vendor/` quanto na pasta `app/engine` dos projetos existentes.

### Adicionado

- Colunas calculadas no Schema Builder: `stored_as()` / `storedAs()` e `virtual_as()` /
  `virtualAs()` geram `GENERATED ALWAYS AS (...) STORED|VIRTUAL` no MySQL e
  `AS (...) [PERSISTED]` no SQL Server.
- Fila: o worker respeita `$tries` e `$backoff` de cada job e chama `failed()` quando o job
  falha definitivamente.
- Fila: `$timeout` do job é aplicado quando o PHP tem a extensão `pcntl` (Linux/macOS).
- Fila: `php mucrm jobs:run --queue=nome` processa só os jobs de uma fila (coluna `queue`).
- Testes automatizados do framework (`composer test`) e integração contínua no GitHub Actions.

### Alterado

- `foreignId()` passa a gerar `BIGINT UNSIGNED`, o mesmo tipo de `id()`.
- `phpmailer/phpmailer` passa a exigir `^7.4`, que corrige vulnerabilidades das versões
  anteriores.
- Mensagens de log da fila em uma linha e em português.

### Corrigido

- A conexão configurava o modo de busca do PDO com um método inexistente
  (`set_attribute`); o PDO direto voltou a devolver arrays associativos.
- Código morto removido do despacho de rotas (`router\dispatch`).
- Exemplo corrompido no comentário de `support\styler\rules`.

### Obsoleto

- Facade `support\facades\resource`: não há serviço correspondente no engine. Será
  removida na 2.0.

### Atenção ao atualizar projetos existentes

- **`foreignId()`**: em tabelas criadas com `increments()` (INT), use `unsignedInteger()` e
  `foreign()` na chave estrangeira; `foreignId()` agora gera BIGINT. Tabelas já criadas no
  banco não são alteradas.
- **Gramáticas próprias**: `compile_queue_next_job()` recebeu o parâmetro opcional
  `bool $filterByQueue = false`. Uma classe que estenda `eloquent\query\grammar` precisa
  declarar o mesmo parâmetro.
- **Colunas calculadas**: combinar `stored_as()`/`virtual_as()` com `default()`,
  `useCurrent()` ou `autoIncrement` agora lança `builder_exception`.
- **Jobs**: `$tries`, `$backoff` e `$timeout` declarados no job passam a valer. Com
  `pcntl` (comum no PHP CLI do Linux), um job que passar de `$timeout` (padrão 60 s) é
  interrompido e conta como falha: aumente `$timeout` nos jobs mais demorados, mantendo-o
  abaixo de 90 s, tempo após o qual o worker considera a reserva abandonada.

[2.5.3]: https://github.com/devkavod/mucrm-framework/releases/tag/2.5.3
[2.5.2]: https://github.com/devkavod/mucrm-framework/releases/tag/2.5.2
[2.5.1]: https://github.com/devkavod/mucrm-framework/releases/tag/2.5.1
[2.5.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.5.0
[2.4.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.4.0
[2.3.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.3.0
[2.2.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.2.0
[2.1.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.1.0
[2.0.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.0.0
[1.0.1]: https://github.com/devkavod/mucrm-framework/releases/tag/1.0.1
[1.0.0]: https://github.com/devkavod/mucrm-framework/releases/tag/1.0.0
