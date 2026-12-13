<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\model_finder;

/**
 * Papéis no banco: o que cada usuário pode por causa dos papéis dele.
 *
 * Usado pelo permissions quando a permissão pedida não tem closure. As tabelas vêm de
 * php mucrm publish:roles; o model do usuário usa a trait has_roles.
 *
 * Uma permissão do papel vale para o nome exato ('invoice.approve'), para um grupo
 * ('invoice.*' libera todas as 'invoice.') ou para tudo ('*').
 *
 * Cache: as permissões de cada usuário ficam no store 'roles' (o driver do cache do
 * app) por auth.roles_cache_minutes (config/auth.php, padrão 60). Qualquer mudança de papel
 * (dar, tirar, apagar papel, mudar as permissões dele) troca a "versão" do cache, e
 * todo usuário volta a ler do banco. Mexeu nas tabelas direto no SQL? roles::flush_cache().
 */
final class roles
{
    /** Chave da versão do cache: trocar a versão invalida o cache de todos. */
    private const VERSION_KEY = 'roles:version';

    /** Uma versão nunca expira na prática (10 anos, em minutos). */
    private const VERSION_MINUTES = 5256000;

    /** Nome de permissão aceito num papel: 'invoice.approve', 'invoice.*' ou '*'. */
    public const NAME_PATTERN = '/^(\*|[A-Za-z0-9_\-:]+(\.[A-Za-z0-9_\-:]+)*(\.\*)?)$/';

    /** @var array<string, bool> Classe => usa has_roles (a resposta não muda no processo). */
    private static array $usesRoles = [];

    /**
     * O usuário (ou, sem usuário, o model do login) usa papéis no banco?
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
     * Algum papel do usuário libera a permissão?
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
     * Uma permissão dada ao papel cobre a pedida? '*' cobre tudo; 'invoice.*' cobre
     * 'invoice.approve' e 'invoice.item.edit'.
     */
    public static function grants(string $granted, string $ability): bool
    {
        if ($granted === '*' || $granted === $ability) {
            return true;
        }

        return str_ends_with($granted, '.*') && str_starts_with($ability, substr($granted, 0, -1));
    }

    /**
     * Permissões do usuário pelos papéis (do cache ou do banco).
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
     * Nomes de permissão usados em algum papel (sem os grupos '.*' e '*'). Usado pelo
     * page.props.can do Inertia e pelo permission:list.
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
     * Permissão => papéis que a têm (com os grupos). Usado pelo permission:list.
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
     * As tabelas existem? (o projeto rodou o publish:roles e o migrate)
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
     * Todo usuário volta a ler os papéis do banco (troca a versão do cache).
     * Chamado sozinho por role e has_roles a cada mudança.
     */
    public static function flush_cache(): void
    {
        self::store()->put(self::VERSION_KEY, bin2hex(random_bytes(8)), self::VERSION_MINUTES);
    }

    /** Confere um nome de permissão antes de gravar no papel. */
    public static function assert_valid_name(string $name): void
    {
        if (strlen($name) > 150 || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(
                "Permissão inválida: [{$name}]. Use 'grupo.acao', 'grupo.*' ou '*' (letras, números, _, - e :)."
            );
        }
    }

    /**
     * Tipo e chave do usuário em role_user: o apelido do morph_map (ou a classe) e o id.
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

    /** Versão atual do cache; criada na primeira vez. */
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
