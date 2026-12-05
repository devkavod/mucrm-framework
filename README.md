# MUCRM Framework

Engine do MUCRM Game Framework, distribuída como pacote Composer.

## Instalação

```bash
composer require devkavod/mucrm-framework
```

As classes continuam no namespace `MUCRM\engine\...` (ex.: `use MUCRM\engine\core\kernel;`).
O código da aplicação não muda: só o local de onde o engine é carregado (`vendor/` em vez de `app/engine/`).

## Requisitos

- PHP 8.1 ou superior
- Extensões: `curl`, `json`, `openssl`, `pdo`
- Extensão PDO do banco usado: `pdo_mysql`, `pdo_sqlsrv`, `pdo_dblib` ou `pdo_pgsql`
- Recomendadas: `fileinfo` e `gd` (upload de arquivos/imagens), `mbstring`

## Estrutura esperada na aplicação

O engine resolve tudo a partir da raiz da aplicação (a pasta passada para `kernel::boot()`):

| Pasta / arquivo            | Uso                                                        |
|----------------------------|------------------------------------------------------------|
| `config/`                  | Configurações (`system.php`, `app.php`, ...)               |
| `routes/*.php`             | Rotas                                                      |
| `app/modules/*/routes*.php`| Rotas dos módulos (`MUCRM\modules\...`)                    |
| `app/http/middlewares/`    | Middlewares (`MUCRM\http\middlewares\...`)                 |
| `app/shared/jobs/`         | Jobs agendados (`MUCRM\shared\jobs\...`)                   |
| `database/migrations/`     | Migrations                                                 |
| `themes/`                  | Temas e views                                              |
| `storage/`                 | Cache, logs e arquivos gerados (precisa de escrita)        |

O `composer.json` da aplicação deve manter o autoload do próprio código:

```json
"autoload": {
    "psr-4": { "MUCRM\\": "app/" },
    "files": ["app/autoload.php", "bootstrap/helpers.php"]
}
```

`app/autoload.php` define `MUCRM_ROOT`, `MUCRM_BASE_PATH` e `MUCRM_APP_PATH` apontando para a
raiz da aplicação (usado por comandos que rodam sem boot, como `php mucrm cache:clear`).

A autenticação usa o model `MUCRM\modules\account\models\user` da aplicação.

## Boot

`bootstrap/app.php`:

```php
use MUCRM\engine\core\kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

kernel::boot(dirname(__DIR__));

return kernel::class;
```

CLI (`mucrm` na raiz da aplicação): `php mucrm cron:run`, `php mucrm jobs:run`, `php mucrm migrate`, etc.
O agendador deve ser executado por `php mucrm cron:run` (cron do servidor a cada minuto).

## Migrando um projeto que usa `app/engine/`

1. `composer require devkavod/mucrm-framework`
2. Apague a pasta `app/engine/` (senão o autoload do projeto continua usando a cópia antiga).
3. `composer dump-autoload -o`
4. Ajuste arquivos do projeto que apontem fisicamente para `app/engine/` (ex.: `tests/bootstrap.php`).
