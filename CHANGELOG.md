# Changelog

Todas as mudanças relevantes do MUCRM Framework são registradas aqui.

O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o projeto
adota o [Versionamento Semântico](https://semver.org/lang/pt-BR/).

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
- Fila: o worker pode processar uma fila específica (coluna `queue`).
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
- **Jobs**: `$tries`, `$backoff` e `$timeout` declarados no job passam a valer. Com os
  padrões, as novas tentativas seguem iguais (3 tentativas, esperas de 10 s e 30 s). Com
  `pcntl` (comum no PHP CLI do Linux), um job que passar de `$timeout` (padrão 60 s) é
  interrompido e conta como falha: aumente `$timeout` nos jobs mais demorados, mantendo-o
  abaixo de 90 s, tempo após o qual o worker considera a reserva abandonada.

[1.0.0]: https://github.com/devkavod/mucrm-framework/releases/tag/v1.0.0
