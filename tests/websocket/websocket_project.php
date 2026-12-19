<?php

namespace MUCRM\Tests\websocket;

use PDO;

/**
 * Projeto dos testes do WebSocket: login por sessão, API com token e uma view em PHP puro.
 *
 * O banco é um SQLite em storage/banco.sqlite que se apresenta como MySQL, dividido pelos
 * processos (servidor web, websocket:serve e o próprio teste).
 */
final class websocket_project
{
    public const KEY = 'chave-do-teste-de-projeto-websocket-0123456789';

    /** @return array<string, string> */
    public static function files(int $port = 8090): array
    {
        $key       = self::KEY;
        $framework = str_replace('\\', '/', dirname(__DIR__, 2));

        return [
            'config/system.php' => <<<PHP
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => '',
    'app_key'     => '{$key}',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'session'     => ['idle_minutes' => 120, 'absolute_minutes' => 0],
    'database'    => ['default' => 'mysql', 'mysql' => ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'nao_usado', 'username' => 'root', 'password' => '']]],
    'health'      => ['checks' => ['websocket'], 'token' => 'token-de-saude'],
    'websocket'   => ['enabled' => true, 'host' => '127.0.0.1', 'port' => {$port}, 'url' => ''],
];
PHP,
            'config/auth.php' => <<<'PHP'
<?php

return ['allowed' => ['*'], 'model' => \MUCRM\shared\models\user::class];
PHP,
            'config/cors.php' => <<<'PHP'
<?php

return [
    'paths'           => ['api/*', '_websocket'],
    'allowed_origins' => ['https://app.empresa.com.br'],
    'allowed_methods' => ['*'],
    'allowed_headers' => ['*'],
];
PHP,
            // Os processos filhos abrem o SQLite; o teste em processo troca por outro.
            'bootstrap/app.php' => <<<PHP
<?php

use MUCRM\\engine\\core\\kernel;

require_once dirname(__DIR__) . '/vendor/autoload.php';

kernel::boot(dirname(__DIR__));

require_once '{$framework}/tests/websocket/websocket_project.php';

\\MUCRM\\engine\\eloquent\\container::set('db', \\MUCRM\\engine\\database\\connection::swap_for_test(
    new \\MUCRM\\Tests\\websocket\\sqlite_as_mysql(dirname(__DIR__) . '/storage/banco.sqlite')
));

return kernel::class;
PHP,
            'app/shared/models/user.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\auth\concerns\has_api_tokens;
use MUCRM\engine\database\schema;
use MUCRM\engine\notification\notifiable;

class user extends schema
{
    use has_api_tokens, notifiable;

    protected string $table = 'users';

    protected string $primaryKey = 'id';

    protected bool $timestamps = false;

    protected $fillable = ['name', 'email', 'password'];
}
PHP,
            'app/shared/notifications/invoice_paid.php' => <<<'PHP'
<?php

namespace MUCRM\shared\notifications;

use MUCRM\engine\notification\notification;

class invoice_paid extends notification
{
    public function __construct(private int $invoice)
    {
    }

    public function via(object $notifiable): array
    {
        return ['websocket'];
    }

    public function to_array(object $notifiable): array
    {
        return ['message' => "Fatura {$this->invoice} paga", 'url' => "/faturas/{$this->invoice}"];
    }
}
PHP,
            'app/http/middlewares/authenticate_api.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

class authenticate_api extends \MUCRM\engine\http\middleware\authenticate_api
{
    protected string $alias = 'auth:api';
}
PHP,
            'app/http/middlewares/ensure_api_allowed.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

class ensure_api_allowed extends \MUCRM\engine\http\middleware\ensure_api_allowed
{
    protected string $alias = 'api.allow';
}
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\facades\uri;
use MUCRM\engine\websocket\websocket;
use MUCRM\shared\models\user;
use MUCRM\shared\notifications\invoice_paid;

uri::get('/painel', fn () => view('painel'));

uri::get('/entrar/{id}', function (string $id) {
    auth::login(user::find((int) $id));
    json(['ok' => true]);
});

uri::get('/sair', function () {
    auth::logout();
    json(['ok' => true]);
});

uri::get('/pagar/{id}/{fatura}', function (string $id, string $fatura) {
    user::find((int) $id)->notify(new invoice_paid((int) $fatura));
    json(['falhas' => \MUCRM\engine\notification\notifier::failures()]);
});

uri::get('/pedido/{id}/{pedido}', function (string $id, string $pedido) {
    json(['entregues' => websocket::send(user::find((int) $id), 'order.updated', ['id' => (int) $pedido])]);
});

uri::get('/api/sair', function () {
    request()->user()->logout();
    json(['ok' => true]);
})->middleware('auth:api');
PHP,
            'themes/default/painel.mucrm.php' => "<!doctype html><html><head><?= js_websocket() ?></head><body>Painel</body></html>\n",
            'themes/default/views/errors/500.mucrm.php' => 'erro',
            'themes/default/views/errors/404.mucrm.php' => 'não encontrada',
        ];
    }

    /** Tabelas e duas pessoas: Ana (15) e Bruno (16). */
    public static function create_tables(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, password TEXT)');
        $pdo->exec('CREATE TABLE api_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT, tokenable_type TEXT, tokenable_id TEXT, name TEXT, token TEXT,
            abilities TEXT NULL, last_used_at TEXT NULL, expires_at TEXT NULL, created_at TEXT
        )');
        $pdo->exec("INSERT INTO users (id, name, email, password) VALUES
            (15, 'Ana', 'ana@empresa.com.br', 'hash-da-ana'), (16, 'Bruno', 'bruno@empresa.com.br', 'hash-do-bruno')");
    }
}

/** SQLite em arquivo que se apresenta como MySQL. */
final class sqlite_as_mysql extends PDO
{
    public function __construct(string $file)
    {
        parent::__construct('sqlite:' . $file);

        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_TIMEOUT, 5);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
    }
}
