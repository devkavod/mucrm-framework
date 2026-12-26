<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\eloquent\model;

/**
 * A role created by the company admin (table roles), with its permissions
 * (table permission_role).
 *
 *   $supervisor = role::create(['name' => 'supervisor-vendas', 'description' => 'Supervisor de vendas']);
 *   $supervisor->give_permission('invoice.approve', 'customer.*');
 *   $supervisor->revoke_permission('customer.*');
 *   $supervisor->sync_permissions(['invoice.approve', 'invoice.view']);   // left with only these
 *   $supervisor->permission_names();                                      // ['invoice.approve', 'invoice.view']
 *
 *   $user->assign_role('supervisor-vendas');                              // has_roles trait
 *   can('invoice.approve');                                               // true, with no code change
 *
 * Deleting the role removes it from every user. Each change clears the permission
 * cache (roles::flush_cache).
 */
class role extends model
{
    protected string $table = 'roles';

    protected $fillable = ['name', 'description'];

    /** Cleans the related tables and the permission cache when a role is deleted or renamed. */
    protected static function booted(): void
    {
        // Role deleted: remove it from the users and delete its permissions.
        static::deleted(static function (role $role): void {
            $id = $role->{$role->get_primary_key()};

            foreach (['permission_role', 'role_user'] as $table) {
                static::db()->prepare("DELETE FROM {$table} WHERE role_id = ?")->execute([$id]);
            }

            roles::flush_cache();
        });

        // A new name changes the answer of has_role('...').
        static::updated(static fn () => roles::flush_cache());
    }

    /** The role by name, or null. */
    public static function named(string $name): ?static
    {
        return static::query()->where('name', $name)->first();
    }

    /**
     * The role's permissions, in order.
     *
     * @return list<string>
     */
    public function permission_names(): array
    {
        $statement = static::db()->prepare('SELECT permission FROM permission_role WHERE role_id = ? ORDER BY permission');
        $statement->execute([$this->role_key()]);

        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Gives permissions to the role (ones it already has stay as they are). */
    public function give_permission(string ...$names): static
    {
        $current = $this->permission_names();
        $insert  = static::db()->prepare('INSERT INTO permission_role (role_id, permission) VALUES (?, ?)');

        foreach (array_unique($names) as $name) {
            roles::assert_valid_name($name);

            if (!in_array($name, $current, true)) {
                $insert->execute([$this->role_key(), $name]);
            }
        }

        roles::flush_cache();

        return $this;
    }

    /** Takes permissions off the role. */
    public function revoke_permission(string ...$names): static
    {
        $delete = static::db()->prepare('DELETE FROM permission_role WHERE role_id = ? AND permission = ?');

        foreach (array_unique($names) as $name) {
            $delete->execute([$this->role_key(), $name]);
        }

        roles::flush_cache();

        return $this;
    }

    /**
     * The role is left with exactly these permissions (the "check what it can do" screen).
     *
     * @param list<string> $names
     */
    public function sync_permissions(array $names): static
    {
        $names = array_values(array_unique(array_map('strval', $names)));

        foreach ($names as $name) {
            roles::assert_valid_name($name);
        }

        $current = $this->permission_names();
        $remove  = array_values(array_diff($current, $names));
        $add     = array_values(array_diff($names, $current));

        if ($remove !== []) {
            $this->revoke_permission(...$remove);
        }

        if ($add !== []) {
            $this->give_permission(...$add);
        }

        roles::flush_cache();

        return $this;
    }

    /** Does the role grant the permission? (exact name, 'x.*' group, or '*') */
    public function grants(string $ability): bool
    {
        foreach ($this->permission_names() as $granted) {
            if (roles::grants($granted, $ability)) {
                return true;
            }
        }

        return false;
    }

    /** The model's connection (the same one as the role tables). */
    public static function db(): mixed
    {
        return (new static())->db;
    }

    private function role_key(): mixed
    {
        $key = $this->{$this->get_primary_key()};

        if ($key === null) {
            throw new \LogicException('Salve o papel antes de dar permissões a ele.');
        }

        return $key;
    }
}
