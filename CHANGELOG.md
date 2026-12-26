# Changelog

Todas as mudanças relevantes do MUCRM Framework são registradas aqui.

O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o projeto
adota o [Versionamento Semântico](https://semver.org/lang/pt-BR/).

## [3.50.0] - 2026-12-26

Versão de correções. Não há migration obrigatória. Leia "O que muda de comportamento" antes de
rodar `composer update`, e reinicie `jobs:work` e `websocket:serve` depois.

### Segurança

Esta versão corrige falhas de segurança no login, nos links de senha, nos webhooks, na idempotência
e no preenchimento de models. A atualização é recomendada para todos os projetos. Os detalhes saem no
aviso de segurança do repositório.

- O login conta a tentativa antes de conferir a senha e leva o mesmo tempo com e sem conta.
- Trocar a senha encerra os tokens de API da pessoa. Desliga em
  `auth.revoke_tokens_on_password_change`.
- O login OIDC tem `begin()` e `finish()`, que cuidam de `state`, `nonce` e PKCE.
- O código de 2FA vale uma vez e tem limite de tentativas.
- Avisos por webhook só vão para endereços públicos. `system.webhooks.allow_internal` libera a rede
  interna. No cliente HTTP, `public_only()` faz a mesma conferência.
- Os webhooks enviados assinam também o id do evento.
- As páginas não abrem em iframe de outro site (`X-Frame-Options: SAMEORIGIN`). Configurável em
  `config/security.php`.
- O WebSocket aceita uma lista de sites em `websocket.allowed_origins`. Vazia, aceita qualquer um.

### Adicionado

- `php mucrm publish:stack --vue --react --php [--theme=nome] [--activate]`: cria as pastas da stack
  num projeto que já existe. O mesmo projeto pode ter o tema em PHP, Vue e React. Nenhum arquivo é
  sobrescrito, e a stack em uso só muda com `--activate`. Sem `--theme`, vale o tema ativo.
- Eventos com listeners (`make:listener`), direto ou pela fila, e `event_fake` para os testes.
- `migrate` e `cache:compile` avisam quando falta o `APP_URL` no `.env` do servidor. Sem ele, os e-mails
  de "esqueci a senha" e de confirmação não saem.
- Lotes de jobs com `then()`, `catch()` e `finally()`.
- `rate_limiter::attempt()`, `notifier::failures()` e `cache:prune`.
- `sync()` e `attach()` aceitam colunas da tabela do meio; `with_pivot()` lê essas colunas.
- O layout pode ser só o nome: `protected string $layout = 'dashboard'` usa
  `themes/{tema}/_layouts/dashboard.mucrm.php`.
- Uma parte do site pode ter tema próprio, sem depender do `APP_THEME`:
  `protected string $layout = 'dashboard._layouts.app'` usa `themes/dashboard/`. Em Vue e React, a
  página também abre com o JavaScript desse tema, e o `<Link>` passa de um tema para o outro.
- `create()` em `belongs_to_many` grava o registro e já faz a ligação, numa transação só.

### Corrigido

- **Consultas:** as condições escritas na relação valem também em `with()`, `with_count()` e
  `where_has()`; `or_where()` não sai mais do registro pai; `drop()` apaga também em `has_one` e
  `morph_one`.
- **Gravação:** `increment()` mantém as casas decimais; o id criado é o certo mesmo com trigger;
  `first_or_create()` e `update_or_create()` aguentam dois pedidos no mesmo momento; `sync()` não
  repete linhas.
- **Bancos:** booleano, data, paginação e limite iguais em MySQL, MariaDB, PostgreSQL e SQL Server.
- **Transações:** depois de um deadlock numa transação de dentro, a de fora não confirma mais pela
  metade.
- **SQL Server pelo FreeTDS (`dblib`):** um deadlock não derruba mais o PHP; um erro ao apagar tabela
  aparece, em vez de passar em silêncio.
- **Migrations:** dois servidores não migram o mesmo banco ao mesmo tempo; `--pretend` não grava nada;
  `migrate:fresh` funciona no PostgreSQL; a pasta da trava é criada quando falta;
  migrations criadas no mesmo segundo rodam na ordem em que foram criadas; `migrate:fresh` apaga
  também tabelas antigas que apontam para uma mais nova; `->index('nome')` usa o nome escolhido.
- **Filas:** um job não se perde quando o worker cai, não roda em dois workers ao mesmo tempo e não
  volta para sempre quando derruba o processo. O worker abre a conexão de novo quando ela cai e não
  passa idioma, login nem transação de um job para o próximo.
- **Agendador:** uma tarefa com erro não para as outras, e o cron aceita listas e faixas.
- **Cache:** contadores do Redis sem script; um valor que não pode ser guardado não apaga o anterior;
  dois `cache:prune` ao mesmo tempo (ou um `cache:clear`) não apagam mais um valor recém-gravado.
- **HTTP:** a rota escrita é lida como texto, não como expressão regular; `HEAD` responde como `GET`;
  registro que não existe responde 404; quem pede JSON recebe o erro em JSON.
- **HTTP:** um handler que devolve um model, uma lista ou uma página de models responde em JSON, sem os
  campos de `$hidden`. Antes a resposta saía vazia. O título de uma página não aparece mais na
  seguinte.
- **WebSocket:** uma conexão parada não trava as outras, e a memória tem limite.
- **Configuração:** `config_write` não transforma mais `127.0.0.1` em `127001`, `1.5` em `15` e
  `0123` em `123`, nem altera textos com parênteses.
- **Vite:** o build não mostra mais o aviso sobre o formato do `vite.js`. Com Vue e React no mesmo
  projeto, o `@/` de uma página de módulo aponta para o tema da mesma stack, com o `default` primeiro.
- **Formulários:** `with_input()` devolve em `old()` tudo o que a pessoa digitou, menos as senhas.
- **Flags:** `cache:clear` não apaga mais as flags ligadas, e `app('flag')` funciona desde o início.
- **Spans:** o endereço é guardado sem o que vem depois do `?`; um erro no exportador não derruba a
  página.
- **CLI:** `make:page`, `make:module`, `make:mail`, `make:auth` e `publish:view` seguem o tema e a
  stack do projeto. `auth()` e a sessão funcionam num comando que já escreveu na tela.
- **CLI:** `--help` não executa o comando; comando ou opção errada para com erro, sem mexer em nada.
- **PHP:** funciona do 8.1 ao 8.5, sem avisos de função antiga.

### O que muda de comportamento

- `update()`, `destroy()` e `increment()` com `limit()`, `offset()` ou `join()` lançam
  `LogicException`. Busque os ids antes e use `where_in()`.
- `with_count()` de uma relação que não existe lança erro. Antes a contagem sumia.
- `limit(0)` devolve zero linhas. `paginate()` com `join()` conta as linhas.
- `find()` e `refresh()` sempre consultam o banco. Depois de uma gravação, as leituras ficam no banco
  principal até o fim da requisição ou do job.
- Um erro no `after_commit` chega a quem chamou, com os dados já gravados: não repita a gravação.
- `created_at` e `updated_at` com cast são objetos de data logo depois do `save()`.
- `change()` descreve a coluna inteira em todos os bancos: repita `nullable()` e `default()`.
- `coluna->chave` funciona em `where()` e `or_where()`. Nos outros métodos, use a versão `_raw()`.
- Funções na ordenação vinda da URL são recusadas. Use `raw()` no seu código.
- As variáveis internas do motor não aparecem mais dentro das views.
- Um array devolvido pelo handler vira JSON.
- Rota com expressão regular solta não funciona mais. Use `{id:int}` e os outros tipos.
- `res()->stream()` não grava na sessão dentro da função.
- Sem `APP_KEY`, a criptografia dá erro. Em produção, sem `APP_URL`, os links de senha e de
  confirmação de e-mail também.
- Um job com dado que não vira JSON dá erro ao ser enviado, não na fila.
- `make:model` cria o id numérico (`$table->id()`). Para UUID, use `--uuid`, ou escreva na migration e
  ponha `use has_uuids` no model. Os models que já existem não mudam.
- `--force` é pedido fora de `local`, `testing`, `development` e `dev`.
- `key:generate` e `key:rotate` apagam a configuração compilada: rode `cache:compile`.
- As métricas guardadas no Redis recomeçam do zero.
- `create()` em `belongs_to_many` já liga o registro: tire o `attach()` que vinha depois.
- Com `APP_DEBUG` ligado, gravar num model sem `$fillable` dá erro dizendo o que falta. Em produção,
  o campo continua sendo ignorado.

## [3.49.1] - 2026-12-24

### Alterado

- O pacote se apresenta como o que é, um framework PHP para qualquer tipo de projeto: descrição
  e palavras-chave do `composer.json`, README, página de erro, mensagens e exemplos. Os dados
  dos testes falam de clientes, empresas e contatos.
- A página `Welcome` do `publish:inertia` mostra o ícone (`images/icon.png`) com o nome em
  texto, e não usa mais a `images/logo.png`.
- As exceções do ORM começam com `MUCRM Framework`. Só muda o texto: nenhum método,
  configuração ou comportamento mudou.

## [3.49.0] - 2026-12-18

### Adicionado

- WebSocket nativo: a notificação aparece na tela de quem está com o site aberto, sem
  recarregar. Sem Node, sem pacote e sem serviço de fora: o servidor é o
  `php mucrm websocket:serve`.
  - Canal `websocket` nas notificações: `via()` devolve `['database', 'websocket']`. A página
    recebe o `to_websocket()` ou, sem ele, o `to_array()`. Funciona na hora e pela fila.
  - `websocket::send($user, 'order.updated', ['id' => $order->id])` para qualquer aviso, sem
    notificação. Aceita uma lista de pessoas.
  - Vue e React: `onNotification()` e `onMessage()` de `@mucrm/websocket`. Uma conexão por
    página, que volta sozinha quando cai.
  - PHP puro: `<?= js_websocket() ?>` no layout, e cada mensagem vira um evento
    (`mucrm:notification`, `mucrm:order.updated`) no `window`. Sem npm e sem build.
  - API: app de celular e site em outro domínio usam o token da API
    (`connectToApi(url, token)` em JavaScript; em outra linguagem, `GET /_websocket` com o
    Bearer devolve o endereço e o passe).
  - Cada pessoa só recebe o que é dela: o passe é assinado pela `APP_KEY`, vale 60 segundos
    e não vai na URL. A conexão acaba junto com a sessão ou com o token da API, e cai no
    logout e na troca de senha.
  - `websocket_fake` para os testes do projeto, e a checagem `websocket` no `GET /up`.
  - Limite por processo: 992 conexões no Linux e 224 no Windows. Cheio, as próximas abas
    tentam de novo mais tarde.

### Corrigido

- `auth:api` respondia 500 quando o token era válido: o `token_manager` declarava um tipo que
  não existe. Agora tem teste.

### Como ligar num projeto que já existe

1. No `config/system.php`:

   ```php
   'websocket' => [
       'enabled' => env('WEBSOCKET_ENABLED', false),
       'host'    => env('WEBSOCKET_HOST', '127.0.0.1'),
       'port'    => env('WEBSOCKET_PORT', 8090),
       // Endereço para o navegador; vazio: ws://localhost:8090/ws em local e /ws no site em produção
       'url'     => env('WEBSOCKET_URL', ''),
   ],
   ```

2. No `.env`: `WEBSOCKET_ENABLED=true`.
3. `php mucrm websocket:serve`, com Supervisor ou systemd no servidor (como o `jobs:work`).
4. No servidor, o Nginx ou o Apache repassa o `/ws`. No Nginx, dentro do `server`:

   ```nginx
   location = /ws {
       proxy_pass http://127.0.0.1:8090;
       proxy_http_version 1.1;
       proxy_set_header Upgrade $http_upgrade;
       proxy_set_header Connection "upgrade";
       proxy_set_header Host $host;
   }
   ```

   No Apache, com `mod_proxy` e `mod_proxy_wstunnel`, dentro do `VirtualHost`:

   ```apache
   ProxyPass "/ws" "ws://127.0.0.1:8090/ws"
   ```

Para usar de outro domínio, ponha `'_websocket'` em `paths`, no `config/cors.php`.

## [3.48.0] - 2026-12-18

### Adicionado

- `event::dispatch()`: o código que se repetia em vários lugares (e-mail, aviso, log) fica
  numa classe só, chamada pelo alias. A classe tem o nome que você quiser, e o
  `protected string $alias = 'invoice_paid'` diz como ela é chamada:
  `event::dispatch('invoice_paid', $customer, $invoice)` entrega os dados ao `handle()`.
  - As classes ficam em `app/shared/events` e `app/modules/{módulo}/events`.
  - Roda na hora, e um erro no `handle()` chega a quem chamou. O que é pesado vai para a fila
    dentro do `handle()` (`mailer::queue()` ou um job).
  - Alias que não existe, ou repetido em duas classes, para com um erro claro.
- `php mucrm make:event {nome} [--alias=] [--module=]` cria a classe. Sem `--alias`, o alias é o
  nome da classe (num módulo, `finance.invoice_paid`).

## [3.47.0] - 2026-12-18

### Adicionado

- Inertia (Vue e React) sem tela branca. Já vem em todo projeto novo (`publish:inertia`):
  - `js_recovery()` na root view, antes do `vite()`: se um arquivo do build não carrega
    (atualização no ar, aba antiga, internet ruim), a página recarrega sozinha, até 4 vezes.
    Depois disso mostra um aviso com o botão "Tentar de novo". Com `npm run dev` não
    recarrega, para o erro do Vite continuar na tela.
  - `handleExpiredSession(router, toast.error)` de `@mucrm/inertia`: sessão vencida no meio
    de um envio (419) vira um aviso, em vez da página de erro numa janela branca. Quem ainda
    está logado continua com o que digitou; quem não está vai para o login.
- Textos em `errors.recovery` (pt_BR e en); o projeto pode trocar em `lang/{idioma}/errors.php`.

### Como ligar num projeto que já existe

Opcional. Na root view (`themes/{tema}/app.mucrm.php`), antes do `vite()`:

```php
<?= js_recovery() ?>
```

No `app.js` ou `app.jsx`:

```js
import { handleExpiredSession, resolvePage } from '@mucrm/inertia'

handleExpiredSession(router, toast.error)
```

## [3.46.0] - 2026-12-18

### Adicionado

- "Continuar conectado" de verdade: com `auth::attempt(..., remember: true)`, o aparelho
  volta logado depois que a sessão vence, por 30 dias sem uso (cada uso renova o prazo).
  Vale por guard, e também em `auth::login($user, $guard, remember: true)`,
  `auth::login_from_oidc(..., remember: true)` e no login com segundo fator, que só lembra
  o aparelho depois do código.
- Segurança do login lembrado: o banco guarda só o SHA-256 do segredo do cookie. Sair
  esquece o aparelho; trocar a senha ou o segundo fator derruba os outros aparelhos. O
  `session.absolute_minutes` continua sendo o limite máximo, com ou sem lembrar.
- `config/auth.php`: bloco `remember` (`table`, `days`, `cookie`). `days => 0` desliga.
- A tabela `remember_tokens` já vem no projeto novo (skeleton 2.5.0) e no `make:auth`. Num
  projeto que já existe, `php mucrm publish:remember` cria a migration.
- `remember_login::prune()` apaga os registros vencidos, para chamar num comando agendado.

### Corrigido

- `auth::attempt(..., true)` aceitava o "lembrar", mas não lembrava: o login caía junto com
  a sessão.
- `make:module` mostrava "Rota:" no meio das mensagens em inglês.
- Os testes acompanham os textos em inglês da 3.44.0; o CI falhava desde então.

### Como ligar num projeto que já existe

Opcional: sem a tabela, o login segue como antes e um aviso vai para o log quando alguém
marca "lembrar".

```bash
php mucrm publish:remember
php mucrm migrate
```

## [3.45.0] - 2026-12-15

### Alterado

- `make:auth` gera rotas e textos em inglês: `/login`, `/register`, `/logout`,
  `/forgot-password`, `/reset-password`, `/email/verify` e `/email/resend`
  (antes `/entrar`, `/cadastro`, `/sair`, etc.). Stubs, URLs assinadas, helpers
  JS de URL e testes alinhados aos novos paths.

## [3.44.0] - 2026-12-15

### Adicionado

- MUCRM Translator completo em cima do Translator já existente: `available_locales()`,
  grupos `.json` (merge depois do PHP; app por cima do engine), validação de
  locale (`[A-Za-z0-9_\-]+`) e `translator::catalog()` / `groups_for()`.
- Compilador `lang_compiler` e CLI opcional `lang:list` / `lang:build` /
  `lang:clear` / `lang:publish`. Bundles ESM em
  `public/build/assets/lang/{locale}-{hash}.js` + `public/build/lang/manifest.json`.
- Integração Vite nativa (mesmo padrão das rotas): `resources/js/lang.php` +
  plugin `mucrm()` — `npm run build` emite os bundles via `emitFile`;
  `npm run dev` grava em disco e observa `lang/` (e `engine/lang`) sem comando
  manual. Stubs em `stubs/lang/{pt_BR,en}/`.
- Frontend `@mucrm/lang.js`: `t()`, `t.choice()`, `t.load()`, locale/fallback;
  props Inertia `locale` e `fallbackLocale` (sem catálogo nas shared props).
  Inicialização: `bootFromPage()` + `hydrateFromWindow()` (MUCRM Translator Initialization).
- `js_lang()` na root view: embute o catálogo do idioma ativo (+ fallback) em
  `window.__MUCRM_TRANSLATOR__` para o `t()` no primeiro paint, sem flash de chaves
  ao trocar o locale.
- `intended_url()` + `localeSwitchUrl()`: troca de idioma volta para a URL atual
  (`?redirect=` seguro ou Referer), sem cair na home.
- `publish:inertia` e o skeleton já saem com MUCRM Translator + toasts prontos:
  `lang/` (pt_BR/en), middleware `set_locale`, rota `locale.switch`, `js_lang()` +
  `bootFromPage` no layout, `t()` na Welcome, `availableLocales` no
  `config/inertia.php`, e `Toaster` + `router.on('flash')` no `app.js` / `app.jsx`
  (vue-sonner / sonner).

## [3.43.0] - 2026-12-13

### Adicionado

- SQL Server: opções `encrypt` (`true`, `false` ou `'strict'`) e
  `trust_server_certificate` no bloco `connection` do `sqlsrv` e nas conexões nomeadas.
  O ODBC Driver 18 liga a criptografia e confere o certificado; com certificado
  autoassinado a conexão falhava com "certificate verify failed" e não havia como
  configurar. Vazio continua usando o padrão do driver; valor inválido em `encrypt`
  para a conexão com erro claro.
- Testes ao vivo contra serviços reais: Redis (cache, rate limiter, sessão, fila
  completa com vários workers ao mesmo tempo), S3 (nomes com acento, arquivo de 3 MB em
  stream, link temporário aberto por HTTP, link vencido ou adulterado), concorrência do
  cache com 8 processos, relações polimórficas e as migrations de um projeto (skeleton,
  `make:auth`, `publish:audits`, `publish:roles`) no MySQL, PostgreSQL e SQL Server.
  O CI ganhou o job `live`, que sobe esses serviços e roda a suíte inteira contra eles.

### Corrigido

- Redis: `add_seconds()` não era atômico. O phpredis ignora `['nx' => true]` e a chave
  era sobrescrita, então todos os processos "ganhavam" a trava: idempotência, trava do
  agendador e das métricas não protegiam nada com o cache no Redis. O job único
  (`$unique`) da fila Redis tinha o mesmo defeito e entrava duas vezes. Agora é
  `SET NX EX` de verdade.
- Redis: `increment_seconds()` (contador do rate limiter) perdia tentativas com
  requisições simultâneas (1.200 tentativas viravam cerca de 250). Agora soma dentro do
  Redis, numa operação só.
- Cache em arquivo: trava, contador e escrita passam a usar `flock` no arquivo da chave.
  Antes, em Linux, vários processos pegavam a mesma trava, o contador perdia somas e a
  leitura podia ver o arquivo vazio no meio de uma escrita. A leitura não apaga mais o
  arquivo vencido (podia apagar o valor que outro processo acabou de gravar); o mesmo
  vale para o `get()` do Redis.
- Lotes (`queue::batch`): com vários workers, jobs terminados sumiam da contagem
  (200 viravam 41). O registro de cada job agora acontece sob trava.
- Fila Redis: dois workers podiam devolver à fila o mesmo job abandonado, e ele rodava
  duas vezes. Só quem tira o job da lista de reservados o devolve.
- Redis: falha de conexão e senha recusada dizem qual servidor (`host:porta`), sem
  mostrar a senha. `database` apontando para um banco que não existe falhava em silêncio
  e gravava tudo no banco 0; agora para com erro.
- Relações polimórficas (`morph_many`, `morph_one`, `morph_to`) no PostgreSQL: com
  `*_id` em texto e chave do dono inteira, `with()`, `with_count()` e `where_has()`
  falhavam com "operator does not exist: character varying = integer" (o audit trail
  também). A comparação agora converte a chave do dono para texto no PostgreSQL e no SQL
  Server. No SQL Server, `morph_to` com dono de chave UUID voltava `null` no eager
  loading (o banco devolve o UUID em maiúsculas).
- `where_has()` / `where_doesnt_have()` no SQL Server: um `order_by()` na relação ia
  para dentro do `EXISTS` e o banco recusava a consulta.
- PHP 8.4: `http\response::json()` gerava o aviso "Implicitly marking parameter $key as
  nullable is deprecated" (o parâmetro agora é `?string`).

## [3.42.1] - 2026-12-13

### Corrigido

- `php mucrm`: o aviso de comando do app com nome repetido mostrava o caminho completo
  do arquivo que vale quando a pasta do projeto chegava com nome curto do Windows
  (`C:\Users\RUNNER~1\...`); agora mostra o caminho relativo, como os outros avisos.

## [3.42.0] - 2026-12-13

### Adicionado

- Webhook de saída assinado: com `'secret'` no `to_webhook()` (ou o método
  `webhook_secret()` do notifiable), cada tentativa leva `X-Webhook-Id` (o mesmo em todas
  as tentativas), `X-Timestamp` (a hora daquela tentativa) e `X-Signature`
  (`sha256=` + HMAC-SHA256 de `{X-Timestamp}.{corpo}`). O corpo assinado é exatamente o
  que sai pelo cURL.
- Pela fila, o segredo vai cifrado com a `APP_KEY` no payload, e o envio tenta de novo com
  espera crescente: padrão 5 tentativas com 30 s, 2 min, 10 min e 1 h
  (`system.webhooks.tries` e `system.webhooks.backoff`, ou `tries` e `backoff` na
  mensagem). A mensagem também aceita `headers` e `id`.
- `http\webhook_signature`: `sign()`, `headers()` e `check()` (janela de 300 s, vários
  segredos para a troca, várias assinaturas no cabeçalho).
- Middleware `webhook.signature:{nome}` para webhook de entrada, com o segredo em
  `system.webhooks.incoming.{nome}.secret`: recusa com 401 o que vier sem assinatura, com
  assinatura errada, com o corpo trocado ou com `X-Timestamp` fora da janela. O mesmo
  evento (`X-Webhook-Id`; sem ele, a assinatura) roda uma vez só: a repetição recebe a
  resposta da primeira. Erro 5xx no handler não fica guardado, e a nova tentativa do
  remetente processa.
- `http::with_body()` / `pending_request::with_body()`: envia o corpo exatamente como
  está. O `http_fake::recorded()` ganhou a chave `body`.
- `middleware\idempotency::guard()`: o guarda de idempotência para outras chaves.

### Mudado

- O canal `webhook` envia o JSON pelo corpo pronto (mesmo conteúdo de antes) e manda
  `User-Agent: MUCRM-Webhook`. O envio preparado para a fila ganhou `headers`, `id`,
  `tries` e `backoff`.
- `send_notification_job` usa as tentativas e as esperas que o canal pedir.

### Corrigido

- SQL Server pelo `dblib` (FreeTDS): a sessão não recebia as opções SET (só o `sqlsrv`
  recebia). O FreeTDS abre a conexão com `ANSI_NULLS`, `ANSI_PADDING`, `ANSI_WARNINGS`,
  `ARITHABORT` e `CONCAT_NULL_YIELDS_NULL` desligados, e todo INSERT numa tabela com
  índice filtrado (ex.: `UNIQUE ... WHERE nickname IS NOT NULL`) falhava com "INSERT
  failed because the following SET options have incorrect settings". A migration passava
  porque o reparo de `ANSI_NULLS` aplicava as opções naquela sessão; as requisições não.
  Agora `dblib` recebe as mesmas opções do `sqlsrv` na conexão de escrita, em cada réplica
  de leitura e em toda reconexão.
- Depois dos SET, a sessão do SQL Server é conferida (`SESSIONPROPERTY`, com o
  `@@OPTIONS` quando ele não responde). Se o servidor não ficou com alguma opção, a
  conexão não é usada e o erro diz qual (ex.: `ARITHABORT = OFF (esperado ON)`).
  `connection::sqlsrv_session_options($pdo)` mostra o estado da sessão.

## [3.41.0] - 2026-12-13

### Adicionado

- `/up` com checagens: `database`, `cache` (com Redis: grava e lê uma chave), `queue`
  (a fila responde; job pronto esperando mais que `queue_max_delay_seconds`, padrão 300,
  vira alerta), `storage` (grava e apaga um arquivo) e `disk` (menos que
  `disk_min_free_mb` livre, padrão 500, vira alerta). Escolha em
  `system.health.checks`; sem a chave, valem `database`, `cache` e `queue`.
- Checagens do projeto em `app/health.php` (nome ⇒ função, ou
  `['check' => função, 'critical' => false]`) ou com `health::register()`. A função
  devolve `true`/`null` (ok), `false` ou um texto (falhou) ou um array com `status`.
  Exceção conta como falha.
- Status geral: `ok`, `degraded` (alerta, ou falha de checagem não crítica; continua
  200) e `down` (falha crítica: 503). O Redis caiu, o `/up` responde 503.
- `/up?detail=1` mostra mensagem, tempo e números de cada checagem (tamanho e atraso de
  cada fila, MB livres). Pede `system.health.token` (`Authorization: Bearer`,
  `X-Health-Token` ou `?token=`); sem token configurado, fica fechado.
- Métricas para o Prometheus: `metrics::increment()`, `metrics::timing()`,
  `metrics::gauge()` e `metrics::measure()`. Os valores ficam em memória e vão para o
  store `metrics` uma vez por requisição (ou por job), com trava curta; com o cache no
  Redis, os servidores somam no mesmo lugar.
- `GET /metrics` no formato texto do Prometheus, desligado por padrão
  (`system.metrics.enabled`) e protegido por `system.metrics.token`. Rota própria do
  projeto em `/metrics` vence.
- Métricas automáticas: `http_requests_total` e `http_request_duration_ms` por método e
  rota (o padrão declarado, `/pedidos/{id}`, não uma série por id), `db_queries_total` e
  `db_query_duration_ms` por operação, `queue_jobs_total` e `queue_job_duration_ms` por
  fila e job, e `queue_size` e `queue_oldest_job_age_seconds` lidos na hora da leitura.
- Interface `queue\reports_queue_stats` (`stats()`: prontos, agendados, em processamento
  e a espera do mais velho por fila), nos drivers database e redis.
- O kernel lê o `traceparent` recebido (W3C) e continua o trace de quem chamou: o span
  raiz usa o mesmo trace_id e fica como filho do span de quem chamou. Cabeçalho inválido
  começa um trace novo. `tracer::continue_from()` e `tracer::parse_traceparent()`.
- `router::current_route_uri()`: o padrão da rota que atendeu.

### Mudado

- O kernel fecha o span `http.request` também quando a requisição termina com `exit`
  (antes o `finally` não rodava e o span raiz não era exportado). O span ganha
  `http.status_code` e fica marcado com erro numa exceção.

## [3.40.0] - 2026-12-13

### Adicionado

- Papéis no banco: o admin da empresa cria o papel ("supervisor-vendas"), marca as
  permissões e dá o papel aos usuários, sem deploy. `php mucrm publish:roles` cria a
  migration das tabelas `roles`, `permission_role` e `role_user` (o vínculo guarda o tipo
  e o id do usuário: serve para qualquer guard e para chave UUID).
- Model `auth\role`: `role::named()`, `give_permission`, `revoke_permission`,
  `sync_permissions`, `permission_names` e `grants`. Uma permissão do papel vale para o
  nome exato (`invoice.approve`), para um grupo (`invoice.*`) ou para tudo (`*`). Nome
  inválido é recusado. Apagar o papel tira ele de todos os usuários.
- Trait `auth\has_roles` no user: `assign_role`, `remove_role`, `sync_roles` (confere
  todos os nomes antes de mexer), `has_role` (um ou uma lista), `roles`, `role_names` e
  `role_permissions`.
- `can()`, o middleware `can:` e o `page.props.can` do Inertia consultam os papéis
  quando a permissão não tem closure. A ordem é sempre o `'*'` do app, o `'*'` do módulo,
  a closure da permissão e, só sem closure, os papéis: uma closure em
  `app/permissions.php` ainda pode negar (ou liberar) o que o papel diria.
- Cache das permissões de cada usuário no store `roles` (`auth.roles_cache_minutes`,
  padrão 60). Qualquer mudança feita pelos models troca a versão do cache e vale na
  próxima verificação; mudança direta no SQL pede `roles::flush_cache()`.
- `permission:list` mostra de onde vem cada permissão: o arquivo da closure, `banco:`
  com os papéis, ou o aviso de que a closure vence o papel.
- `permissions::source()`: `closure`, `papéis` ou `null`.

### Mudado

- Com `has_roles` no model do login, pedir uma permissão sem closure não grava mais o
  aviso "Permissão não definida" no log: quem responde são os papéis.

## [3.39.0] - 2026-12-13

### Adicionado

- Auditoria: trait `audit\auditable` no model. Cada criação, alteração, exclusão e
  restauração grava uma linha em `audits` com o model (apelido do `morph_map` ou a
  classe), o id, o evento (`created`, `updated`, `deleted`, `restored`, `anonymized`),
  os campos que mudaram (antes e depois), o autor, o IP real (proxies confiáveis) e o
  `request_id` da requisição. Nunca entram os campos de `$hidden`, a chave e os
  timestamps; `protected array $auditExclude` tira outros; campo com cast `encrypted`
  aparece como `[cifrado]`. Um `save()` que só muda o `updated_at` ou que troca o valor
  pelo mesmo em outro formato (`'5000.00'` e `5000`) não gera linha. Leitura com
  `$cliente->audits` (na ordem, com `with('audits')` numa consulta), `$audit->changes()`,
  `$audit->user` e `$audit->auditable`.
- Model `audit\audit`: `audit::as_user($usuario, fn)` (comando e job agindo por alguém),
  `audit::resolve_user_using(fn)`, `audit::without_auditing(fn)`, `audit::scrub()` e
  `audit::record()`. O autor vem do token da API ou da sessão; no CLI, de `as_user`. Erro
  ao gravar a auditoria não é engolido: numa transação, a alteração volta junto.
- `php mucrm publish:audits`: migration da tabela `audits` com a data de agora (nunca
  publica duas vezes). Config `system.audit.connection` (outro banco) e
  `system.audit.retention_days` (o `model:prune` apaga as mais velhas).
- LGPD: contrato `privacy\personal_data` (`of_subject`, `export_personal_data`,
  `anonymize`), com `retention_reason()` opcional para o registro que a lei manda guardar.
  `php mucrm privacy:export {titular}` grava o arquivo do titular em
  `storage/app/privacy` (o nome não leva o CPF ou o e-mail; `--output=` escolhe outro).
  `php mucrm privacy:anonymize {titular}` lista o que faria; com `--force` anonimiza numa
  transação, troca nas auditorias antigas os valores pessoais por `[anonimizado]` e grava
  uma linha `anonymized` só com os valores novos. `privacy\privacy::export()` e
  `privacy::anonymize()` para uma tela do encarregado.
- Retenção: trait `eloquent\concerns\prunable` com `prunable()` (a consulta do que
  apagar) e `pruning()` opcional. `php mucrm model:prune [--model=] [--pretend]
  [--chunk=1000]` apaga em lotes, pelo `delete()` de cada registro (os eventos e a
  auditoria rodam; com `soft_deletes` a linha sai de verdade, inclusive da lixeira).
  O `cron:run` põe o `model:prune` na fila em `system.prune.schedule` (padrão
  `0 3 * * *`; `null` desliga) quando há algo para podar.
- `eloquent\model_finder`: acha os models do app (toda pasta `models` dentro de `app/`),
  os que usam uma trait e os que implementam uma interface.

### Mudado

- O `run_command_job` aceita também os comandos do framework feitos para o agendador
  (hoje, só o `model:prune`); `application::is_schedulable()`.

## [3.38.0] - 2026-12-13

### Adicionado

- `testing\test_case`: teste de feature que chama as rotas pelo kernel inteiro, dentro do
  PHPUnit, sem servidor (rota, middleware, sessão, CSRF, validação, Inertia e cabeçalhos
  de segurança). `get`, `post`, `put`, `patch` e `delete` mandam formulário (com
  `_method`); `get_json`, `post_json`, `put_json`, `patch_json` e `delete_json` mandam o
  método de verdade e o corpo em JSON; `get_inertia` faz a visita Inertia; `call` monta
  qualquer uma. A sessão e os cookies continuam entre as requisições do mesmo teste e o
  token CSRF vai sozinho (`without_csrf_token()` tira). `acting_as($user, $guard)`,
  `with_token`, `with_header(s)`, `with_cookie`, `with_session`, `from` (Referer) e
  `without_exception_handling()`. Erro no app vira resposta 500 com a exceção guardada
  na resposta. `assert_database_has`, `assert_database_missing` e `assert_database_count`.
- `testing\test_response`: `assert_status`, `assert_ok`, `assert_created`,
  `assert_no_content`, `assert_forbidden`, `assert_not_found`, `assert_unprocessable`,
  `assert_redirect`, `assert_see`, `assert_dont_see`, `assert_json` (chaves com ponto),
  `assert_exact_json`, `assert_json_path`, `assert_json_count`, `assert_json_missing_path`,
  `assert_header`, `assert_header_missing`, `assert_cookie`, `assert_session_has`,
  `assert_session_missing`, `assert_validation_error` (JSON 422 ou sessão), `assert_valid`,
  `assert_inertia` e `assert_inertia_missing`. Asserts de status que falham mostram o erro
  do app, o redirect e os erros de validação.
- `testing\refresh_database`: `migrate:fresh` uma vez por processo no banco de teste
  (`protected bool $seed = true` roda os seeders) e cada teste numa transação desfeita no
  fim; `connections_to_transact()` inclui conexões nomeadas. Para antes de mexer no banco
  sem `APP_ENV=testing`, sem `DB_DATABASE` no `.env.testing` (ou no ambiente do CI) ou com
  o mesmo banco do `.env`.
- `.env.testing` lido por cima do `.env` quando `APP_ENV=testing`; nos testes, o cache
  de config compilado é ignorado.
- Factories: `database\factories\factory` com `definition()`, `count`, `state` (array ou
  função), estados com nome, `sequence`, `raw`, `make`, `create`, `after_making`,
  `after_creating`, outra factory como valor (cria o registro relacionado e usa a chave)
  e funções calculadas com os outros atributos. `model::factory($count)` acha
  `database/factories/{model}_factory.php` ou `app/modules/{módulo}/factories/`
  (ou `protected static ?string $factory`).
- `database\factories\fake`: nomes, empresas, e-mails únicos em `example.com`, CNPJ e CPF
  com dígitos certos, celular, CEP, endereço, valores em texto, datas e UUID, sem
  biblioteca de fora; com semente (`new fake(2026)`), os mesmos valores em toda execução.
- `make:factory {model} [--module=] [--model=]`: a definição sai do `$fillable` do model,
  com o valor falso adivinhado pelo nome do campo.
- `connection_proxy::begin_test_transaction()` e `rollback_test_transaction()`: na
  transação do teste, o commit da transação do app roda os `after_commit` dela.

### Mudado

- `make:test` (feature) gera a classe estendendo `testing\test_case`, com
  `$this->get('/')->assert_ok()`.
- As respostas terminam por `kernel::terminate()`: `exit` no site, `http\response_finished`
  no teste. `redirect()`, `abort()`, `json()`, `res()->to()`, `back()`, a validação e o
  `location()` do Inertia passam por ele.
- `http\headers` concentra `header()`, `setcookie()`, `http_response_code()`,
  `headers_list()` e `headers_sent()` do motor; no teste, guarda tudo em memória.
- `request()` vem de `request::current()` (renovado por `request::forget_current()`);
  `request::raw_body()` lê o corpo cru. O roteador relê caminho e método em
  `prepare_request()` antes de cada requisição.
- `session::regenerate()` e `session::destroy()` só mexem no ID com sessão ativa.

### Corrigido

- `url_signer::check()`, `url_signer::check_request()`, `password_reset::check()` e
  `password_reset::reset()` declaravam o tipo `true|string`, que só existe no PHP 8.2 (o
  framework pede ^8.1): agora `bool|string`, com o mesmo valor. Um teste novo barra no
  motor o que só roda no PHP 8.2 (tipos `true`, `false` ou `null` sozinhos, DNF,
  `readonly class`, `Random\Randomizer`).

## [3.37.0] - 2026-12-13

### Adicionado

- Comandos do app no CLI: classe que estende `console\command` em `app/console/commands`
  (namespace `MUCRM\console\commands`) ou `app/modules/{modulo}/commands`, sem registro.
  `$name` (`grupo:acao`), `$description`, `$arguments` (`'x?'` opcional) e `$options`
  (`'x='` recebe valor); `handle(): int` devolve o código de saída (`SUCCESS`, `FAILURE`,
  `INVALID`). `--help`/`-h` mostra o uso; opção desconhecida, argumento faltando ou a mais
  dá o erro e o uso em STDERR com código 2; `--` encerra as opções. `argument()` e
  `option()` com nome não declarado lançam exceção. Ajudantes `line`, `error`, `table` e
  `call` (outro comando, do app ou do framework).
- `php mucrm` sem argumento lista os comandos do app ("Comandos do app"). Classe não
  encontrada, `$name` inválido, repetido ou do framework e argumento obrigatório depois de
  um opcional aparecem na lista com `!` e o motivo.
- `schedule()` e `scheduled_arguments()` no comando: o `cron:run` põe na fila um
  `run_command_job` (uma tentativa, mesma trava por minuto dos jobs); o worker roda o
  comando, guarda no log as últimas 50 linhas da saída, o código e o tempo, e um código
  diferente de 0 vira falha da fila com a última linha de erro.
- Geradores `make:command {nome} [--command=grupo:acao] [--module=]`,
  `make:mail {nome} [--module=]` (classe e view em `emails.{nome}`),
  `make:notification {nome} [--module=]` (pela fila, `via ['mail']`, usa o e-mail que já
  existe) e `make:test {nome} [--unit]` (`tests/feature` ou `tests/unit`).

## [3.36.0] - 2026-12-13

### Adicionado

- `make:auth` também gera "esqueci a senha" e "nova senha" (`password_handler`),
  "confirme seu e-mail" (`verification_handler`), `forgot_password_data`,
  `reset_password_data`, os e-mails `reset_password_mail` e `verify_email_mail` (em
  `app/shared/mailers`, corpo em `themes/{tema}/emails/auth`), as páginas nas três stacks,
  as migrations `create_password_reset_tokens_table` e
  `add_email_verified_at_to_users_table` (pula a que o projeto já tem) e as rotas
  `password.*` e `verification.*`. O cadastro manda o link de confirmação.
- `auth\password_reset`: token de uso único guardado só como SHA-256, prazo
  (`auth.passwords.expire`, 60 min), intervalo entre e-mails da mesma conta
  (`auth.passwords.throttle`, 60 s), um token por e-mail, `prune()` dos vencidos. O
  handler gerado responde igual com ou sem conta e limita 5 pedidos por minuto por IP.
- `auth\email_verification` (link assinado, `auth.verification.expire`) e o middleware
  `verified` (`verified:guard`): no site leva a `verification.notice`, na API dá 403 JSON.
- Regra `password` do validador com a política de `auth.password` (`min`, `max`,
  `letters`, `mixed_case`, `numbers`, `symbols`, `uncompromised`), parâmetros por
  formulário (`password:14,symbols`) e mensagem com tudo o que falta, em pt_BR e en.
  `uncompromised` consulta o Have I Been Pwned por k-anonimato (5 caracteres do SHA-1);
  serviço fora do ar não bloqueia. `auth.password_pwned_endpoint` troca o endereço.
- `system.session.idle_minutes` e `absolute_minutes` (no skeleton,
  `SESSION_IDLE_MINUTES=120` e `SESSION_ABSOLUTE_MINUTES=0`), em qualquer driver de
  sessão; `session::expired()` diz se a sessão caiu por `idle` ou `absolute`.
- A sessão guarda uma marca da senha: trocar a senha (reset, outro aparelho) derruba as
  sessões abertas antes. `auth::update_password()` mantém a sessão atual;
  `auth::logout_other_devices($senha)` derruba as outras. `auth::force_fill()` grava senha
  e `email_verified_at` mesmo fora do `$fillable`.
- `auth::attempt()` regrava o hash da senha quando `hash::needs_rehash()`.
- `publish:auth`: `config/auth.php` com `password`, `passwords` e `verification`.

### Corrigido

- Middleware que para a requisição e já respondeu (`signed` 403, `throttle` 429,
  `verified`, `idempotency`) virava erro 500 no kernel: `dispatch::get_error()` devolvia
  `null` com retorno `int`. Agora `get_error()` é `?int` e o kernel mantém a resposta do
  middleware, sem trocar pela página de erro.

## [3.35.0] - 2026-12-13

### Adicionado

- `support\app_key`: a chave atual (`system.app_key`) e as anteriores
  (`system.previous_keys`, lista ou texto separado por vírgula; no skeleton,
  `APP_PREVIOUS_KEYS`). Grava sempre com a atual; lê tentando a atual e depois cada
  anterior, na ordem.
- `crypt::is_current($payload)` e `crypt::reencrypt($payload)`, para regravar aos poucos
  o que ainda está numa chave anterior. `crypt::check()` aceita HMAC das anteriores.
- `queue::verify_payload()`: o worker aceita job assinado com uma chave anterior;
  `queue::sign_payload()` ganhou o parâmetro opcional `$key`.
- A URL assinada (`url_signer`) confere com as chaves anteriores.
- `php mucrm key:rotate [--keep=N]`: gera a chave nova e passa a atual para as anteriores,
  no `.env` (`APP_KEY` / `APP_PREVIOUS_KEYS`) ou no `config/system.php`; recusa sem
  `previous_keys` configurado, para a chave atual não se perder.
- `php mucrm jobs:restart` (`worker::request_restart()`): cada `jobs:work` sai com o
  motivo `restart` depois do job atual. O `key:rotate` já pede o reinício.
- `about` mostra quantas chaves anteriores estão configuradas.

### Alterado

- `crypt` (e o cast `encrypted`) cifra com a `app_key`, não mais com uma chave fixa
  no código, igual em todo projeto. Sem `app_key`, continua com a fixa. Dados cifrados
  com a fixa num projeto que tem `app_key`: ponha `legacy` em `APP_PREVIOUS_KEYS` até
  regravar (`crypt::reencrypt()`). `crypt::make()` também passa a usar a `app_key`.

### Corrigido

- O docblock de `worker::process()` estava colado na assinatura do método.

## [3.34.0] - 2026-12-13

### Adicionado

- `res()->download($caminho, $nome)` e `res()->file($caminho)` devolvem um
  `http\file_response`: o arquivo sai em blocos de 64 KB, com `Content-Disposition` em
  ASCII e UTF-8 (RFC 6266; quebra de linha, aspas e barras saem do nome), `ETag`,
  `Last-Modified`, `Range` de um intervalo (206, 416 fora do arquivo, `If-Range`) e HEAD
  sem corpo.
- `res()->stream($callback, $nome)` (`http\streamed_response`) e
  `res()->csv($linhas, $nome, $colunas, $opcoes)`: CSV linha a linha a partir de qualquer
  iterável (o generator do `lazy_by_id` mantém a memória constante), com colunas
  `campo => título`, `relacao.campo`, separador, BOM para o Excel, sem cabeçalho e
  proteção contra fórmula (`=`, `+`, `-`, `@` ganham apóstrofo; número negativo não).
  O buffer aberto pelo kernel é fechado antes de enviar e a resposta leva
  `X-Accel-Buffering: no`.
- `storage::read_stream()`, `storage::download()` e `storage::local_file()`. No S3, o
  objeto vem para um `php://temp` (2 MB na memória, o resto em disco).
- `storage::temporary_url($caminho, $minutos, $disco, ['download' => $nome])`: URL
  pré-assinada AWS V4 no S3 (`s3_client::temporary_url()`, até 7 dias) e, no disco local,
  link assinado servido em `/_files/{disco}/{caminho}` antes do roteador
  (`foundation\temporary_files`). HTML, SVG e XML desse caminho sempre baixam.
- `aws_signature::presigned_query()` e `canonical_query()`; o teste confere o exemplo
  oficial da AWS.
- URL assinada: `support\url_signer` (`sign`, `valid`, `check`, `valid_request`),
  `to('rota')->signed($minutos)`, `request()->has_valid_signature()` e o middleware
  `signed` (403 com "Link inválido." ou "Este link expirou.", JSON na API). HMAC-SHA256
  da `app_key` sobre caminho e query, sem o domínio.

### Alterado

- `str::LATIN_ASCII` agora é público (usado no nome ASCII do `Content-Disposition`).
## [3.33.0] - 2026-12-13

### Adicionado

- `mail` com vários destinatários, `cc()`, `bcc()`, `reply_to()` e remetente próprio
  (`from()`; sem ele vale `system.mail.from`). Endereço inválido lança exceção e o nome
  perde quebras de linha; o assunto também.
- Anexos: `attach($caminho, $nome, $mime)`, `attach_data($conteudo, $nome, $mime)` e
  `attach_from_storage($caminho, $disco)`; o MIME vem do conteúdo quando não é informado.
- Versão em texto puro: `text_view()` com uma view própria ou, sem ela, o texto gerado do
  HTML por `html_to_text::convert()`.
- `mailer::queue($para, $mail, $atraso, $fila)` empurra um `send_mail_job` (3 tentativas,
  backoff 30/120/600 s) com a mensagem pronta; anexos de arquivo vão embutidos no
  payload, os do storage vão por referência. Fila padrão em `system.mail.queue`.
- Drivers em `system.mail.driver`: `smtp`, `log` (registra quem receberia, assunto, anexos
  e texto, sem enviar), `array` (guarda em memória) e `http` com Postmark, Resend ou
  Amazon SES v2 (bloco `system.mail.http`). Driver do app com `mailer::extend()`;
  `mailer::use_driver()` troca em tempo de execução.
- `aws_signature::authorization()`: assinatura SigV4 compartilhada entre o S3 e o SES.
- Notificações pela fila: `$queue`, `$onQueue` e `$delay` na `notification`; os canais
  `mail`, `database` e `webhook` implementam `queueable_channel` e entregam por
  `send_notification_job`.
- `mail_fake::queued()`, `assert_queued_to()` (confere to, cc e bcc) e
  `assert_queued_count()`; `assert_sent_to()` também olha cc e bcc.
- O worker aceita os jobs do próprio motor (`send_mail_job`, `send_notification_job`)
  além dos prefixos do app.

### Alterado

- `system.mail.driver` substitui `system.mail.mailer`, que continua lido como reserva.
- SMTP sem `username` não tenta autenticar.
- O canal webhook lança exceção em resposta fora de 2xx, para a fila tentar de novo.
- `mail_fake` monta a mensagem antes de registrar: a view do e-mail precisa existir no
  teste.
## [3.32.0] - 2026-12-13

### Adicionado

- `validator::validate($dados, $regras, $mensagens, $nomes)` devolve um
  `validation\result` (`passes`, `fails`, `errors`, `first`, `has`, `validated`) sem
  tocar na sessão; cada chamada é uma instância própria.
- Regras condicionais: `required_if`, `required_unless`, `required_with`,
  `required_without`, `prohibited_if`, `prohibited` e `sometimes`. Quando a condição não
  pede o campo e ele veio vazio, as outras regras do campo não rodam.
- Comparação: `confirmed`, `same`, `different`, `before`, `after`, `before_or_equal`,
  `after_or_equal` (outro campo ou data; com `date_format` no campo, as datas são lidas
  nesse formato), `gt`, `gte`, `lt` e `lte` (outro campo ou número, comparados como texto
  decimal exato).
- Formato: `regex`, `not_regex`, `uuid`, `ip`, `ipv4`, `ipv6`, `json`, `date_format`
  (estrito: 31/02 não passa) e `digits`.
- Arquivo, pelo conteúdo: `file`, `image` (sem SVG), `mimes`, `mimetypes`, `max_kb` e
  `dimensions`. `request()->check()` coloca o arquivo de `$_FILES` no campo de mesmo nome
  (lista em campo múltiplo); upload recusado pelo PHP cai na mensagem de `file`.
  `uploaded_file::readable_path()` e `real_mime()`.
- Brasil: `cpf`, `cnpj` (numérico e o alfanumérico da Receita de 2026), `cpf_cnpj`, `cep`
  e `phone_br`, com ou sem máscara; o cálculo fica em `validation\brazil`.
- Regras do app: objeto que implementa `validation\rule` (`passes`/`message`), closure na
  lista de regras ou `validator::extend($nome, $fn, $mensagem)`. Regras em lista, além de
  texto, para regex com `|`.
- Campos aninhados e listas no meio do caminho (`items.*.price`, `address.zip`), com
  `:index` nas mensagens.
- Nome dos campos nas mensagens: terceiro parâmetro de `check()`/`validate()` e
  `data::attributes()`. Novos marcadores `:date`, `:format`, `:kb` e `:mimes`.

### Alterado

- Regra com nome desconhecido gera `InvalidArgumentException`; antes era ignorada e o campo
  ficava sem validação.
- `in` compara como texto (`true` não passa mais por `in:pf,pj`) e `integer` recusa
  booleano. As regras antigas recusam lista sem gerar aviso do PHP.
- `exists`/`unique` usam a conexão do container (a mesma do `DB::`), sem depender do alias
  global, e não gravam mais o valor pesquisado no log de erro.

### Corrigido

- Os erros da sessão (`error()`, `validation_errors()`) ficavam num estático lido uma vez:
  num worker de processo longo, a requisição seguinte via os erros da primeira. Agora são
  relidos a cada requisição.
- O tradutor trocava `:value` dentro de `:values`; agora troca o marcador mais longo primeiro.
- `field.*` validava cada item sem os outros dados (`match` e afins não achavam o outro
  campo) e parava no primeiro item com erro.

## [3.31.0] - 2026-12-13

### Adicionado

- Escopos locais: método `scope_nome(builder $q, ...)` no model (public ou protected),
  chamado como `->nome(...)`; o valor devolvido pelo escopo segue na cadeia.
- Escopos globais: `model::add_global_scope($nome, $fn)` no `booted()`. O escopo entra como
  um grupo próprio antes das condições da consulta (`WHERE escopo AND (usuário)`), então um
  `or_where` não escapa dele. Vale em leitura, agregados, `update`/`delete` em massa, `find`,
  relações, `with_count`, `where_has`, `chunk_by_id` e `first_or_create`; `update`/`destroy`
  por id também mantêm o escopo. `find()` de model com escopo global não usa o cache de
  memória, para um registro lido por uma empresa não aparecer para outra no mesmo processo.
  `without_global_scope(...$nomes)`, `without_global_scopes()` e `applied_global_scopes()`.
  Escopo global com JOIN, ORDER BY, GROUP BY, HAVING ou LIMIT gera `LogicException`.
- `has_many_through($final, $meio, $fkMeio, $fkFinal, $chaveLocal, $chaveMeio)`: um JOIN
  pela tabela do meio, que respeita soft delete; funciona com `with`, `with_count` e
  `where_has`.
- Relações polimórficas `morph_many`, `morph_one` e `morph_to` (`associate`/`dissociate`;
  eager loading com uma consulta por tipo, em blocos de 1000 ids). `model::morph_map()` e
  `system.database.morph_map` gravam um apelido em `*_type` no lugar do nome da classe; tipo
  desconhecido gera `RuntimeException`. `where_has`/`with_count` em `morph_to` geram
  `LogicException`.
- Casts `encrypted` e `encrypted:array` (cifra ao gravar, decifra só o que veio do banco;
  falha ao decifrar gera `RuntimeException` com o nome do campo) e enum com valor
  (`status => customer_status::class` ou `'enum:Classe'`; valor inválido gera
  `InvalidArgumentException`, enum sem valor gera `LogicException`).
- `where()` aceita enum com valor (usa o `->value`).

### Corrigido

- `with_count` montava a contagem sem o soft delete e sem os escopos do model relacionado.

## [3.30.0] - 2026-12-13

### Adicionado

- Agregados no SQL: `sum`, `avg`/`average`, `min`, `max` e `aggregate()`, com WHERE, JOIN
  e soft delete. `sum` devolve int em coluna inteira e o texto exato em DECIMAL (`'.30'`
  do SQL Server vira `'0.30'`); sem linhas, `sum` dá 0 e os outros null. No SQL Server o
  AVG usa `* 1.0` para não truncar coluna inteira.
- `pluck($col, $key)` e `value($col)` leem colunas sem montar models.
- `distinct()`, `having()`, `or_having()`, `having_raw()` e `or_having_raw()` (bindings
  depois dos do WHERE), `when()` e `unless()`. Com GROUP BY, HAVING ou DISTINCT, `count()`,
  `exists()` e os agregados calculam sobre as linhas da query (subquery). No SQL Server um
  `distinct()` paginado vira GROUP BY dentro do ROW_NUMBER().
- `chunk_by_id()` e `lazy_by_id()` (generator): andam pela PK (`WHERE id > último`) sem
  OFFSET, com as condições existentes entre parênteses. Coluna e apelido configuráveis.
- `insert()` com lista de linhas: comandos de até 1000 linhas dentro do limite de
  parâmetros (2000 no SQL Server, 30000 nos outros), numa transação quando há mais de um.
  No SQL Server os valores do lote vão como texto (o VALUES de várias linhas não mistura
  tipos).
- `upsert($linhas, $chave, $colunas)`: MySQL `ON DUPLICATE KEY UPDATE`, PostgreSQL
  `ON CONFLICT`, SQL Server `MERGE ... WITH (HOLDLOCK)`. Chave repetida na lista vale a
  última; model com timestamps preenche `created_at`/`updated_at`.
- `first_or_new()`, `first_or_create()` e `update_or_create()`: pelo `save()` do model; o
  erro de chave duplicada de uma criação simultânea é tratado buscando de novo.
- `model::timestamp_columns()`.

### Corrigido

- `count()` e `paginate()` de query com GROUP BY contavam as linhas da tabela, não os grupos.
- `insert([])` gerava SQL inválido; agora não faz nada.

## [3.29.0] - 2026-12-13

### Adicionado

- CORS: `http\cors` com a política de `config/cors.php` (`paths`, `allowed_origins` com
  curinga de subdomínio, `allowed_methods`, `allowed_headers`, `exposed_headers`,
  `max_age`, `supports_credentials`). O kernel atende antes do roteador e da manutenção:
  o preflight dos caminhos de `paths` volta 204 sem passar por middleware nem handler,
  e as demais respostas levam os cabeçalhos. Origem fora da lista não recebe
  `Access-Control-Allow-Origin`; com credenciais a origem é ecoada, nunca `*`; `Vary`
  sempre. Middleware `cors` para uma rota fora de `paths`. `php mucrm publish:cors`.
- Middleware `throttle`: `throttle:60,1` (60 por minuto), `throttle:30` e limitadores com
  nome (`throttle:api`) declarados em `app/http/rate_limits.php`
  (`php mucrm publish:rate-limits`) ou com `rate_limits::define()`. `rate_limit` com
  `per_second`, `per_minute`, `per_hour`, `per_day`, `none`, `by_ip`, `by_user` e
  `by(fn)`; vários limites por nome; função que decide por requisição. Janela fixa no
  cache (`system.cache.default`), conta por usuário do `auth:api`, login da sessão ou IP
  real (proxies confiáveis). `X-RateLimit-Limit`/`Remaining` em toda resposta; 429 com
  `Retry-After` e `X-RateLimit-Reset`, JSON em `/api` e em pedidos JSON.
- `request()->api_user()`: o usuário injetado pelo `auth:api`, sem consultar a sessão.

## [3.28.0] - 2026-12-13

### Adicionado

- Os oito níveis do PSR-3 em `log` e `log_writer` (`debug`, `info`, `notice`, `warning`,
  `error`, `critical`, `alert`, `emergency`) e `system.log.level` como nível mínimo.
  Um nível fora do PSR-3 conta como info.
- `system.log.driver`: `file` (como antes), `daily` (`{canal}-AAAA-MM-DD.log`, apagando os
  de mais de `system.log.days` dias, padrão 14) e `stderr` (contêiner).
- `system.log.format`: `line` (como antes) ou `json`, um objeto por linha com
  `timestamp`, `level`, `channel`, `message`, `request_id`, `trace_id`, `user_id` e `context`.
- Toda linha leva `request_id`, `trace_id` (com tracing) e `user_id`
  (`request_context::set('user_id')` ou o login da sessão, sem consultar o banco).
- Redação: as chaves do contexto que contêm um item de `system.log.redact` (padrão
  `password`, `secret`, `token`, `authorization`, `cookie`, `api_key`, `cpf`, `card`, `cvv`...)
  são gravadas como `***`, em qualquer profundidade.
- Contexto normalizado para JSON: exceção, data, objeto com `__toString`, recurso e UTF-8
  inválido não quebram mais a linha.
- `support\exception_reporter`: ponto único de relato. Grava classe, arquivo, linha,
  código, stack trace, exceções anteriores e o método e caminho da requisição; relata a
  mesma exceção (classe + arquivo + linha) uma vez por `system.log.dedupe_seconds` (60),
  com `repeated` na próxima; ignora `system.log.dont_report`; com `system.log.report_to`
  envia para uma DSN do Sentry (endpoint store) ou um webhook JSON, pelo cliente HTTP do
  motor, sem SDK. Nunca lança.
- `log::settings()`, `log::ambient()`, `log::redact()`, `log::normalize()` e, para testes,
  `log::use_stderr_for_test()`, `log_writer::forget_pruning()`,
  `exception_reporter::use_store()` e `exception_reporter::flush_for_test()`.

### Alterado

- `report($e)` passa pelo `exception_reporter` (antes: só mensagem, arquivo e linha).
- O kernel HTTP relata a exceção não capturada antes de fechar o `request_context`; antes,
  o manipulador global gravava o erro já sem `request_id`. Exceção não capturada no CLI e
  erro fatal (shutdown) também são relatados.
- O worker relata a falha definitiva de um job, com `job_id`, fila e classe.
## [3.27.0] - 2026-12-13

### Adicionado

- `php mucrm jobs:work`: worker que fica de pé para Supervisor, systemd ou Kubernetes.
  Dorme quando a fila está vazia (`--sleep=3`) e sai sozinho em `--max-time`,
  `--memory` (padrão 128 MB) ou `--max-jobs`, para o gerenciador subir um processo
  novo; `--stop-when-empty` sai quando a fila esvazia. Com pcntl, SIGTERM, SIGINT e
  SIGQUIT terminam o job atual antes de sair. Em manutenção, espera sem pegar jobs.
- Prioridade entre filas: `--queue=high,default,low` no `jobs:work` e no `jobs:run`.
  A fila seguinte só é olhada quando as anteriores não têm job, e a ordem recomeça
  a cada job.
- `worker::work()`, `worker::stop()`, `worker::parse_queues()` e `worker::queues()`.
- Jobs falhos: `jobs:failed [--limit=50]`, `jobs:retry {id|all}`, `jobs:forget {id}` e
  `jobs:flush [--older=7d]`, sobre a classe `queue\failed_jobs` (`all`, `find`, `count`,
  `retry`, `retry_all`, `forget`, `flush`) que um painel também pode chamar.
  O job volta para a fila de origem com o mesmo payload assinado e tentativas zeradas.
- Interface `queue\manages_failed_jobs`, implementada pelos drivers database e redis.
  Um driver próprio sem ela continua funcionando; só os comandos de falha explicam
  que ele não guarda jobs falhos.
- `redis_queue` aceita um cliente `\Redis` no construtor (testes).

### Corrigido

- Redis: o worker sem `--queue` tratava a lista `mucrm:queue:failed` como uma fila
  chamada "failed" e reexecutava os jobs falhos sem ninguém pedir.
## [3.26.0] - 2026-12-13

### Adicionado

- Conexões nomeadas em `system.database.connections` (`driver`, `host`, `port`,
  `database`, `username`, `password` e, opcionais, `read`, `lock_timeout_ms`,
  `query_timeout_seconds`, e `charset`/`version` no dblib). Cada uma com driver,
  gramática, réplicas e transação próprios.
- `DB::connection('erp')` e `connection::get_instance('erp')`; no model,
  `protected ?string $connection = 'erp'` e `get_connection_name()`.
- O nome de um bloco de driver também serve (`DB::connection('sqlsrv')` usa
  `system.database.sqlsrv`), e `system.database.default` pode apontar para uma
  conexão nomeada.
- `connection::after_commit($callback, 'erp')`: os callbacks ficam separados por
  conexão; o commit de uma não dispara os da outra.
- `connection::swap_for_test($pdo, [], 'erp')` substitui uma conexão nomeada nos
  testes; `connection::pdo('erp')`.

### Alterado

- O proxy de conexão virou a classe `database\connection_proxy` (antes, duas classes
  anônimas quase iguais: a real e a dos testes). Mesmos métodos; o de testes ganhou
  `grammar()`, `statement()` e `query()` com span. O Query builder pega a gramática
  do driver da conexão que recebeu.

## [3.25.0] - 2026-12-13

### Adicionado

- Transação dentro de transação: as de dentro viram `SAVEPOINT` (SQL Server:
  `SAVE TRANSACTION`). Erro numa de dentro desfaz só até o savepoint dela e relança;
  sem captura, a de fora desfaz o resto. Vale para `DB::transaction()` e para
  `beginTransaction()`/`commit()`/`rollBack()` manuais. `transaction_level()` diz o
  nível atual.
- `DB::transaction($callback, attempts: 3)`: repete a transação inteira quando o
  banco a escolhe como vítima de deadlock (SQLSTATE 40001/40P01, MySQL 1213, SQL
  Server 1205). Só a transação de fora repete.
- O proxy de testes (`connection::swap_for_test()`) ganhou `transaction()`.

### Corrigido

- `DB::transaction()` dentro de outra quebrava com "There is already an active
  transaction".
- `connection::after_commit()` (o outbox da fila) passa a saber o nível: roda uma
  vez no commit da transação de fora, e o rollback de uma aninhada descarta só o que
  ela agendou.

## [3.24.0] - 2026-12-13

### Corrigido

- Cast `decimal` virava `float`: `DECIMAL(15,2)` lido pelo model perdia o formato e
  a conta em PHP podia errar centavo. Agora devolve texto normalizado; `decimal:2`
  arredonda no texto, metade para cima (`0.125` → `0.13`), sem passar por float.
- `save()` com cast `json`/`array` gravava o texto `"Array"` no banco (o dado se
  perdia). Agora grava JSON.
- `bool` `false` era gravado como texto vazio (MySQL strict e SQL Server recusam).
  Agora grava `0`/`1`.
- Datas (`DateTimeInterface`, inclusive `DateTimeImmutable`) gravam em ISO 8601
  (`Y-m-d\TH:i:s`), o mesmo formato dos timestamps.
- SQL Server: `DECIMAL` menor que 1 voltava como `.30` no `pdo_sqlsrv`. A conexão liga
  `PDO::SQLSRV_ATTR_FORMAT_DECIMALS` (pdo_sqlsrv 5.6+) e devolve `0.30`.

### Adicionado

- `model::decimal_string($valor, $casas)`: o arredondamento do cast, para usar fora
  do model.

## [3.23.0] - 2026-12-13

### Adicionado

- Proxy confiável: `system.trusted_proxies` (IP, CIDR, `'private'`, `'cloudflare'` ou
  `'*'`, em array ou texto separado por vírgula, ex.: `TRUSTED_PROXIES=cloudflare`).
  Só de um proxy da lista o motor aceita `X-Forwarded-For`, `-Proto`, `-Host`, `-Port`
  e `-Ssl`. Nova classe `http\trusted_proxy` (`client_ip()`, `is_secure()`, `host()`).
- `request()->is_secure()`.

### Corrigido

- `request()->ip()` atrás de balanceador ou Cloudflare devolvia o IP do proxy para todo
  mundo: o `rate_limiter` bloqueava todos de uma vez e o log gravava o IP errado. Com o
  proxy na lista, vem o IP real (lido da direita para a esquerda no `X-Forwarded-For`,
  então o valor que o cliente escreve à esquerda não engana).
- Cookie de sessão e o `XSRF-TOKEN` saíam sem `Secure` com o TLS terminando no
  balanceador.
- URL base e domínio (`to()`, cookies) passam a usar o host e o HTTPS do proxy confiável.

### Alterado

- `X-Forwarded-Proto` deixou de valer vindo de qualquer cliente (HSTS e modo
  manutenção). Quem está atrás de balanceador precisa listar o proxy em
  `system.trusted_proxies`; sem isso, o motor usa só o que o servidor viu.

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

- O método de `uploaded_file` que gravava um BMP no formato de um projeto específico: não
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
  tabela que já existia antes (ex.: de um sistema legado, num `create_if_not_exists`) não é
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
- Trait `inertia_assertions` para testes: `assert_inertia($response, 'customers/Show',
  ['customer.name' => 'Acme'])`, `assert_inertia_has()`, `assert_inertia_missing()` e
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

- No JavaScript, `route()` passa a se chamar `to()`, igual ao PHP: `to('customers.show', { slug })`,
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
