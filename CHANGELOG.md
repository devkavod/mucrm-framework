# Changelog

Todas as mudanças relevantes do MUCRM Framework são registradas aqui.

O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o projeto
adota o [Versionamento Semântico](https://semver.org/lang/pt-BR/).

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

[2.0.0]: https://github.com/devkavod/mucrm-framework/releases/tag/2.0.0
[1.0.1]: https://github.com/devkavod/mucrm-framework/releases/tag/1.0.1
[1.0.0]: https://github.com/devkavod/mucrm-framework/releases/tag/1.0.0
