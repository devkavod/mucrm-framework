<?php

namespace MUCRM\engine\auth;

use Closure;
use MUCRM\engine\core\kernel;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\log;
use ReflectionFunction;

/**
 * Permissões do app em um arquivo só: app/permissions.php devolve um array
 * "nome da permissão" => closure que recebe o usuário e responde true/false.
 *
 *   // app/permissions.php
 *   return [
 *       'admin.access' => fn (user $user) => $user->role === 'admin',
 *       'product.edit' => fn (user $user, product $product) => $product->user_id === $user->id,
 *   ];
 *
 *   can('admin.access');               // no handler, na view, no data object
 *   can('product.edit', $product);
 *   ->middleware('can:admin.access');  // na rota
 *
 * Cada módulo pode ter o seu app/modules/{modulo}/permissions.php, e os nomes dele ganham
 * o prefixo do módulo: 'post.edit' em app/modules/blog/permissions.php vira
 * 'blog.post.edit' (um nome que já começa com 'blog.' fica como está). Assim um módulo
 * nunca troca a regra de outro sem querer. O app/permissions.php não tem prefixo e vence:
 * para substituir a regra de um módulo, escreva lá o nome completo ('blog.post.edit').
 *
 * A chave '*' roda antes de todas: devolva true para liberar tudo (ex.: super admin),
 * false para negar tudo, ou null para seguir para a permissão pedida. O '*' de um módulo
 * vira 'blog.*' e roda só antes das permissões 'blog.' (depois do '*' do app).
 *
 * Sem usuário logado a resposta é false, sem chamar a closure. Para liberar visitantes,
 * deixe o usuário anulável: fn (?user $user) => true.
 *
 * Papéis no banco (php mucrm publish:roles e a trait has_roles no user): a permissão que
 * não tem closure é respondida pelos papéis do usuário, criados pelo admin sem deploy.
 * A ordem é sempre: o '*' do app, o '*' do módulo, a closure da permissão e, só sem
 * closure, os papéis. Assim uma closure ainda pode negar o que um papel daria.
 */
final class permissions
{
    /** @var array<string, Closure>|null Permissões carregadas (null = ainda não leu os arquivos). */
    private static ?array $abilities = null;

    /** @var array<string, string> Nome => arquivo que definiu a permissão (relativo à raiz). */
    private static array $files = [];

    /** @var array<string, string> Nome => arquivo do módulo que o app/permissions.php substituiu. */
    private static array $replaced = [];

    /**
     * O usuário atual pode? Confere a permissão para o usuário da API (token) e para
     * cada guard logado na sessão (user, admin...): basta um deles poder.
     */
    public static function allows(string $ability, mixed ...$arguments): bool
    {
        $users = self::current_users();

        if ($users === []) {
            return self::check(null, $ability, ...$arguments);
        }

        foreach ($users as $user) {
            if (self::check($user, $ability, ...$arguments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Confere a permissão para um usuário específico (null = visitante).
     *
     *   permissions::check($seller, 'product.edit', $product);
     */
    public static function check(?object $user, string $ability, mixed ...$arguments): bool
    {
        $abilities = self::abilities();
        $closure   = self::runs_before($ability) ? null : ($abilities[$ability] ?? null);

        // Sem closure, quem responde são os papéis do banco (se o app usa has_roles).
        if ($closure === null && (self::runs_before($ability) || !roles::in_use($user))) {
            log::warning("Permissão não definida: [{$ability}]. Defina em app/permissions.php ou no permissions.php do módulo.");

            return false;
        }

        // Primeiro o '*' do app, depois o do módulo ('blog.*' para 'blog.post.edit').
        foreach (self::before_names($ability) as $before) {
            if (!isset($abilities[$before]) || !self::accepts($abilities[$before], $user)) {
                continue;
            }

            $answer = ($abilities[$before])($user, $ability, ...$arguments);

            if ($answer !== null) {
                return $answer === true;
            }
        }

        if ($closure === null) {
            return $user !== null && roles::user_can($user, $ability);
        }

        if (!self::accepts($closure, $user)) {
            return false;
        }

        return $closure($user, ...$arguments) === true;
    }

    /**
     * De onde vem a resposta da permissão: 'closure' (app/permissions.php ou de um
     * módulo), 'papéis' (banco) ou null (não definida).
     */
    public static function source(string $ability): ?string
    {
        if (self::runs_before($ability)) {
            return null;
        }

        if (isset(self::abilities()[$ability])) {
            return 'closure';
        }

        return roles::in_use(null) ? 'papéis' : null;
    }

    /**
     * Permissões que dependem só do usuário (sem model), já respondidas para o usuário
     * atual. É o que o Inertia manda em page.props.can.
     *
     * @return array<string, bool>
     */
    public static function for_current_user(): array
    {
        $result = [];

        foreach (self::abilities() as $ability => $callback) {
            if (self::runs_before($ability) || self::required_arguments($callback) > 1) {
                continue;
            }

            $result[$ability] = self::allows($ability);
        }

        // Permissões que só existem nos papéis do banco (as com nome exato).
        if (self::uses_roles()) {
            foreach (roles::permission_names() as $ability) {
                if (!array_key_exists($ability, $result)) {
                    $result[$ability] = self::allows($ability);
                }
            }
        }

        return $result;
    }

    /**
     * Encerra a requisição com 403: JSON { message } em API/JSON, a página de erro 403
     * no site. Usado pelo middleware can: e pelo authorize() dos data objects.
     */
    public static function deny(string $message = 'Você não tem permissão para esta ação.'): never
    {
        if (request()->expects_json()) {
            json(['message' => $message], 403);
        }

        abort(403);
    }

    /**
     * Nomes das permissões definidas (sem os '*', que rodam antes das outras).
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_values(array_filter(array_keys(self::abilities()), static fn ($name) => !self::runs_before($name)));
    }

    /**
     * Todas as permissões, com o arquivo de onde vieram. Usado pelo permission:list.
     *
     * @return array<string, array{callback: Closure, file: string, replaces: string|null}>
     */
    public static function definitions(): array
    {
        $definitions = [];

        foreach (self::abilities() as $name => $callback) {
            $definitions[$name] = [
                'callback' => $callback,
                'file'     => self::$files[$name] ?? 'permissions::define()',
                'replaces' => self::$replaced[$name] ?? null,
            ];
        }

        ksort($definitions);

        return $definitions;
    }

    /**
     * Acrescenta (ou troca) permissões em tempo de execução. Útil em testes.
     *
     * @param array<string, Closure> $abilities
     */
    public static function define(array $abilities): void
    {
        self::$abilities = array_merge(self::abilities(), $abilities);
    }

    /**
     * Esquece as permissões carregadas; a próxima consulta lê os arquivos de novo.
     */
    public static function flush(): void
    {
        self::$abilities = null;
        self::$files     = [];
        self::$replaced  = [];
    }

    /**
     * Lê os permissions.php dos módulos (com o prefixo de cada módulo) e, por último,
     * app/permissions.php, que vence. Uma vez por requisição.
     *
     * @return array<string, Closure>
     */
    private static function abilities(): array
    {
        if (self::$abilities !== null) {
            return self::$abilities;
        }

        $app = rtrim(str_replace('\\', '/', kernel::base_path('app')), '/');

        self::$abilities = [];

        foreach (glob($app . '/modules/*/permissions.php') ?: [] as $file) {
            $module = basename(dirname($file));

            foreach (self::read($file) as $name => $callback) {
                self::add(self::module_name($module, $name), $callback, $file);
            }
        }

        if (is_file($app . '/permissions.php')) {
            foreach (self::read($app . '/permissions.php') as $name => $callback) {
                self::add($name, $callback, $app . '/permissions.php');
            }
        }

        return self::$abilities;
    }

    /**
     * Nome com o prefixo do módulo: 'post.edit' → 'blog.post.edit', '*' → 'blog.*'.
     * Um nome que já começa com o módulo ('blog.post.edit') fica como está.
     */
    private static function module_name(string $module, string $name): string
    {
        if ($name === '*') {
            return $module . '.*';
        }

        return str_starts_with($name, $module . '.') ? $name : $module . '.' . $name;
    }

    /**
     * Lê um arquivo de permissões.
     *
     * @return array<string, Closure>
     */
    private static function read(string $file): array
    {
        $defined = require $file;

        if (!is_array($defined)) {
            throw new \UnexpectedValueException("{$file} precisa devolver um array de permissões.");
        }

        foreach ($defined as $name => $callback) {
            if (!$callback instanceof Closure) {
                throw new \UnexpectedValueException("A permissão [{$name}] em {$file} precisa ser uma closure.");
            }
        }

        return $defined;
    }

    /** Registra uma permissão e o arquivo dela (e qual arquivo ela substituiu, se for o caso). */
    private static function add(string $name, Closure $callback, string $file): void
    {
        $file = self::relative($file);

        if (isset(self::$files[$name]) && self::$files[$name] !== $file) {
            self::$replaced[$name] = self::$files[$name];
        }

        self::$abilities[$name] = $callback;
        self::$files[$name]     = $file;
    }

    /** '*' e 'blog.*' rodam antes das outras permissões; não são pedidas com can(). */
    private static function runs_before(string $name): bool
    {
        return $name === '*' || str_ends_with($name, '.*');
    }

    /**
     * Quem roda antes de uma permissão: '*' e, se ela tem prefixo, '{prefixo}.*'.
     *
     * @return list<string>
     */
    private static function before_names(string $ability): array
    {
        $dot = strpos($ability, '.');

        return $dot === false ? ['*'] : ['*', substr($ability, 0, $dot) . '.*'];
    }

    private static function relative(string $file): string
    {
        $base = rtrim(str_replace('\\', '/', kernel::base_path()), '/') . '/';
        $file = str_replace('\\', '/', $file);

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }

    /** Algum usuário logado (ou o model do login) usa papéis, e as tabelas existem? */
    private static function uses_roles(): bool
    {
        $inUse = roles::in_use(null);

        foreach (self::current_users() as $user) {
            $inUse = $inUse || roles::in_use($user);
        }

        return $inUse && roles::tables_exist();
    }

    /**
     * Usuários logados agora: o da API (token Bearer) e o de cada guard da sessão.
     *
     * @return list<object>
     */
    private static function current_users(): array
    {
        $users = [];

        $apiUser = request()->user();

        if ($apiUser !== null) {
            $users[] = $apiUser;
        }

        foreach (auth::guards() as $guard) {
            $user = auth::user($guard);

            if ($user !== null && !in_array($user, $users, true)) {
                $users[] = $user;
            }
        }

        return $users;
    }

    /**
     * A closure aceita este usuário? Visitante (null) só quando o primeiro parâmetro
     * é anulável (?user $user) ou tem null como padrão.
     */
    private static function accepts(Closure $callback, ?object $user): bool
    {
        if ($user !== null) {
            return true;
        }

        $parameter = (new ReflectionFunction($callback))->getParameters()[0] ?? null;

        if ($parameter === null) {
            return true; // fn () => true: não olha o usuário
        }

        return ($parameter->hasType() && $parameter->allowsNull())
            || ($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null);
    }

    /**
     * Quantos parâmetros obrigatórios a closure tem (usuário + models).
     */
    private static function required_arguments(Closure $callback): int
    {
        return (new ReflectionFunction($callback))->getNumberOfRequiredParameters();
    }
}
