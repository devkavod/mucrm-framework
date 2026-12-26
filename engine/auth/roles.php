<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\model_finder;

/**
 * Roles in the database: what each user can do because of their roles.
 *
 * Used by permissions when the requested permission has no closure. The tables come from
 * php mucrm publish:roles; the user model uses the has_roles trait.
 *
 * A role permission matches the exact name ('invoice.approve'), a group
 * ('invoice.*' allows every 'invoice.'), or everything ('*').
 *
 * Cache: each user's permissions stay in the 'roles' store (the app's cache driver)
 * for auth.roles_cache_minutes (config/auth.php, default 60). The cache has a version number:
 * any role change (give, take, delete a role, change its permissions) changes the number, and
 * every user reads from the database again. Changed the tables directly in SQL? Call
 * roles::flush_cache().
 */
final class roles
{
    /** Cache key of the version number. A new number makes every user's cache be read again. */
    private const VERSION_KEY = 'roles:version';

    /** A version practically never expires (10 years, in minutes). */
    private const VERSION_MINUTES = 5256000;

    /** Permission name accepted on a role: 'invoice.approve', 'invoice.*', or '*'. */
    public const NAME_PATTERN = '/^(\*|[A-Za-z0-9_\-:]+(\.[A-Za-z0-9_\-:]+)*(\.\*)?)$/';

    /** @var array<string, bool> Class => uses has_roles (the answer does not change during the process). */
    private static array $usesRoles = [];

    /**
     * Does the user (or, with no user, the login model) use database roles?
     */
    public static function in_use(?object $user): bool
    {
        $class = $user !== null ? get_class($user) : self::auth_model();

        if ($class === null) {
            return false;
        }

        return self::$usesRoles[$class] ??= class_exists($class)
            && in_array(has_roles::class, model_finder::traits_of($class), true);
    }

    /**
     * Does any of the user's roles grant the permission?
     */
    public static function user_can(object $user, string $ability): bool
    {
        if (!self::in_use($user)) {
            return false;
        }

        foreach (self::permissions_of($user) as $granted) {
            if (self::grants($granted, $ability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a permission granted to the role cover the one asked for? '*' covers everything; 'invoice.*' covers
     * 'invoice.approve' and 'invoice.item.edit'.
     */
    public static function grants(string $granted, string $ability): bool
    {
        if ($granted === '*' || $granted === $ability) {
            return true;
        }

        return str_ends_with($granted, '.*') && str_starts_with($ability, substr($granted, 0, -1));
    }

    /**
     * The user's permissions from their roles (from the cache or the database).
     *
     * @return list<string>
     */
    public static function permissions_of(object $user): array
    {
        $key = self::user_key($user);

        if ($key === null) {
            return [];
        }

        $store  = self::store();
        $cached = $store->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $names = self::load_permissions($user);

        $store->put($key, $names, self::cache_minutes());

        return $names;
    }

    /**
     * Permission names used on some role (without the '.*' groups and '*'). Used by
     * Inertia's page.props.can and by permission:list.
     *
     * @return list<string>
     */
    public static function permission_names(): array
    {
        $key    = 'roles:' . self::version() . ':names';
        $store  = self::store();
        $cached = $store->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $names = [];

        foreach (role::db()->query('SELECT DISTINCT permission FROM permission_role')->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            $name = (string) $name;

            if ($name !== '*' && !str_ends_with($name, '.*')) {
                $names[] = $name;
            }
        }

        sort($names);

        $store->put($key, $names, self::cache_minutes());

        return $names;
    }

    /**
     * Permission => roles that have it (including the groups). Used by permission:list.
     *
     * @return array<string, list<string>>
     */
    public static function permission_roles(): array
    {
        $rows = role::db()->query(
            'SELECT pr.permission, r.name FROM permission_role pr INNER JOIN roles r ON r.id = pr.role_id ORDER BY pr.permission, r.name'
        )->fetchAll(\PDO::FETCH_ASSOC);

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row['permission']][] = (string) $row['name'];
        }

        return $map;
    }

    /**
     * Do the tables exist? (the project ran publish:roles and migrate)
     */
    public static function tables_exist(): bool
    {
        try {
            role::db()->query('SELECT 1 FROM permission_role WHERE 1 = 0');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Every user reads the roles from the database again (changes the cache version number).
     * Called on its own by role and has_roles on every change.
     */
    public static function flush_cache(): void
    {
        self::store()->put(self::VERSION_KEY, bin2hex(random_bytes(8)), self::VERSION_MINUTES);
    }

    /** Checks a permission name before saving it on the role. */
    public static function assert_valid_name(string $name): void
    {
        if (strlen($name) > 150 || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(
                "Permissão inválida: [{$name}]. Use 'grupo.acao', 'grupo.*' ou '*' (letras, números, _, - e :)."
            );
        }
    }

    /**
     * User type and id as saved in role_user: the short name in morph_map (or the class) and the id.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function user_columns(object $user): ?array
    {
        if (!$user instanceof model) {
            return null;
        }

        $key = $user->{$user->get_primary_key()};

        if ($key === null || $key === '') {
            return null;
        }

        return [$user->get_morph_class(), (string) $key];
    }

    /** @return list<string> */
    private static function load_permissions(object $user): array
    {
        [$type, $id] = self::user_columns($user);

        $statement = role::db()->prepare(
            'SELECT DISTINCT pr.permission FROM permission_role pr'
            . ' INNER JOIN role_user ru ON ru.role_id = pr.role_id'
            . ' WHERE ru.user_type = ? AND ru.user_id = ?'
        );
        $statement->execute([$type, $id]);

        $names = array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
        sort($names);

        return $names;
    }

    private static function user_key(object $user): ?string
    {
        $columns = self::user_columns($user);

        if ($columns === null) {
            return null;
        }

        return 'roles:' . self::version() . ':user:' . hash('sha256', $columns[0] . '|' . $columns[1]);
    }

    /** Current cache version; created the first time. */
    private static function version(): string
    {
        $store   = self::store();
        $version = $store->get(self::VERSION_KEY);

        if (!is_string($version) || $version === '') {
            $version = bin2hex(random_bytes(8));
            $store->put(self::VERSION_KEY, $version, self::VERSION_MINUTES);
        }

        return $version;
    }

    private static function store(): store
    {
        return cache_manager::store('roles');
    }

    private static function cache_minutes(): int
    {
        $minutes = function_exists('config') ? config('auth.roles_cache_minutes') : null;

        return is_numeric($minutes) && (int) $minutes > 0 ? (int) $minutes : 60;
    }

    /** @return class-string|null */
    private static function auth_model(): ?string
    {
        $model = function_exists('config') ? config('auth.model') : null;

        if (is_string($model) && $model !== '') {
            return $model;
        }

        return class_exists(\MUCRM\shared\models\user::class) ? \MUCRM\shared\models\user::class : null;
    }
}
