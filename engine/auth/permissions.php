<?php

namespace MUCRM\engine\auth;

use Closure;
use MUCRM\engine\core\kernel;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\log;
use ReflectionFunction;

/**
 * App permissions in one file: app/permissions.php returns an array of
 * "permission name" => closure that receives the user and answers true/false.
 *
 *   // app/permissions.php
 *   return [
 *       'admin.access' => fn (user $user) => $user->role === 'admin',
 *       'product.edit' => fn (user $user, product $product) => $product->user_id === $user->id,
 *   ];
 *
 *   can('admin.access');               // in the handler, the view, the data object
 *   can('product.edit', $product);
 *   ->middleware('can:admin.access');  // on the route
 *
 * Each module can have its own app/modules/{module}/permissions.php, and its names
 * get the module prefix: 'post.edit' in app/modules/blog/permissions.php becomes
 * 'blog.post.edit' (a name that already starts with 'blog.' stays as it is). A module
 * never overwrites another module's rule by accident. app/permissions.php has no prefix and wins:
 * to replace a module rule, write the full name there ('blog.post.edit').
 *
 * The '*' key runs before all the others: return true to allow everything (for example a super admin),
 * false to deny everything, or null to continue to the requested permission. A module's '*'
 * becomes 'blog.*' and runs only before 'blog.' permissions (after the app's '*').
 *
 * With nobody logged in the answer is false, and the closure is not called. To allow guests,
 * make the user nullable: fn (?user $user) => true.
 *
 * Roles in the database (php mucrm publish:roles and the has_roles trait on user): a permission
 * with no closure is answered by the user's roles, created by an admin without a deploy.
 * The order is always: the app's '*', the module's '*', the permission closure, and, only with no
 * closure, the roles. A closure can still deny what a role would grant.
 */
final class permissions
{
    /** @var array<string, Closure>|null Loaded permissions (null = the files have not been read yet). */
    private static ?array $abilities = null;

    /** @var array<string, string> Name => file that defined the permission (relative to the root). */
    private static array $files = [];

    /** @var array<string, string> Name => module file that app/permissions.php replaced. */
    private static array $replaced = [];

    /**
     * Can the current user? Checks the permission for the API user (token) and for
     * each guard logged in on the session (user, admin, ...): one of them is enough.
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
     * Checks the permission for a specific user (null = guest).
     *
     *   permissions::check($seller, 'product.edit', $product);
     */
    public static function check(?object $user, string $ability, mixed ...$arguments): bool
    {
        $abilities = self::abilities();
        $closure   = self::runs_before($ability) ? null : ($abilities[$ability] ?? null);

        // With no closure, the database roles answer (when the app uses has_roles).
        if ($closure === null && (self::runs_before($ability) || !roles::in_use($user))) {
            log::warning("Permissão não definida: [{$ability}]. Defina em app/permissions.php ou no permissions.php do módulo.");

            return false;
        }

        // The app's '*' first, then the module's ('blog.*' for 'blog.post.edit').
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
     * Where the permission's answer comes from: 'closure' (app/permissions.php or a
     * module), 'papéis' (database) or null (not defined).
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
     * Permissions that depend only on the user (no model), already answered for the
     * current user. This is what Inertia sends in page.props.can.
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

        // Permissions that exist only on database roles (the ones with an exact name).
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
     * Ends the request with 403: JSON { message } for API/JSON, the 403 error page
     * on the site. Used by the can: middleware and by authorize() on data objects.
     */
    public static function deny(string $message = 'Você não tem permissão para esta ação.'): never
    {
        if (request()->expects_json()) {
            json(['message' => $message], 403);
        }

        abort(403);
    }

    /**
     * Names of the defined permissions (without the '*', which run before the others).
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_values(array_filter(array_keys(self::abilities()), static fn ($name) => !self::runs_before($name)));
    }

    /**
     * Every permission, with the file it came from. Used by permission:list.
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
     * Adds (or replaces) permissions at runtime. Useful in tests.
     *
     * @param array<string, Closure> $abilities
     */
    public static function define(array $abilities): void
    {
        self::$abilities = array_merge(self::abilities(), $abilities);
    }

    /**
     * Forgets the loaded permissions; the next lookup reads the files again.
     */
    public static function flush(): void
    {
        self::$abilities = null;
        self::$files     = [];
        self::$replaced  = [];
    }

    /**
     * Reads the modules' permissions.php (with each module's prefix) and, last,
     * app/permissions.php, which wins. Once per request.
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
     * Name with the module prefix: 'post.edit' → 'blog.post.edit', '*' → 'blog.*'.
     * A name that already starts with the module ('blog.post.edit') stays as it is.
     */
    private static function module_name(string $module, string $name): string
    {
        if ($name === '*') {
            return $module . '.*';
        }

        return str_starts_with($name, $module . '.') ? $name : $module . '.' . $name;
    }

    /**
     * Reads a permissions file.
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

    /** Registers a permission and its file (and which file it replaced, when it did). */
    private static function add(string $name, Closure $callback, string $file): void
    {
        $file = self::relative($file);

        if (isset(self::$files[$name]) && self::$files[$name] !== $file) {
            self::$replaced[$name] = self::$files[$name];
        }

        self::$abilities[$name] = $callback;
        self::$files[$name]     = $file;
    }

    /** '*' and 'blog.*' run before the other permissions; they are not asked for with can(). */
    private static function runs_before(string $name): bool
    {
        return $name === '*' || str_ends_with($name, '.*');
    }

    /**
     * What runs before a permission: '*' and, when it has a prefix, '{prefix}.*'.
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

    /** Does some logged-in user (or the login model) use roles, and do the tables exist? */
    private static function uses_roles(): bool
    {
        $inUse = roles::in_use(null);

        foreach (self::current_users() as $user) {
            $inUse = $inUse || roles::in_use($user);
        }

        return $inUse && roles::tables_exist();
    }

    /**
     * Users logged in right now: the API user (Bearer token) and the one on each session guard.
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
     * Does the closure accept this user? A guest (null) only when the first parameter
     * is nullable (?user $user) or defaults to null.
     */
    private static function accepts(Closure $callback, ?object $user): bool
    {
        if ($user !== null) {
            return true;
        }

        $parameter = (new ReflectionFunction($callback))->getParameters()[0] ?? null;

        if ($parameter === null) {
            return true; // fn () => true: it does not look at the user
        }

        return ($parameter->hasType() && $parameter->allowsNull())
            || ($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null);
    }

    /**
     * How many required parameters the closure has (user + models).
     */
    private static function required_arguments(Closure $callback): int
    {
        return (new ReflectionFunction($callback))->getNumberOfRequiredParameters();
    }
}
