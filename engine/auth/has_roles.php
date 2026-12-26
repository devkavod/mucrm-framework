<?php

namespace MUCRM\engine\auth;

/**
 * User roles (table role_user). Use it on the login model:
 *
 *   class user extends model
 *   {
 *       use has_roles;
 *   }
 *
 *   $user->assign_role('supervisor-vendas', 'financeiro');
 *   $user->remove_role('financeiro');
 *   $user->sync_roles(['supervisor-vendas']);        // left with only these
 *   $user->has_role('supervisor-vendas');            // true
 *   $user->has_role(['financeiro', 'diretoria']);    // any of them?
 *   $user->roles();                                  // the role models
 *   $user->role_names();                             // ['supervisor-vendas']
 *
 * With the trait, can('invoice.approve') checks the roles when the permission has no
 * closure in app/permissions.php. The closure still wins, including '*'.
 *
 * The table keeps the user type (its short name in morph_map, or the class) and the id. This
 * way the same role works for the site user and for an admin on another guard.
 */
trait has_roles
{
    /**
     * The user's roles.
     *
     * @return list<role>
     */
    public function roles(): array
    {
        $ids = $this->role_ids();

        if ($ids === []) {
            return [];
        }

        $roles = [];

        foreach (role::query()->where_in('id', $ids)->order_by('name')->get() as $role) {
            $roles[] = $role;
        }

        return $roles;
    }

    /** @return list<string> Role names, in order. */
    public function role_names(): array
    {
        return array_map(static fn (role $role): string => (string) $role->name, $this->roles());
    }

    /**
     * Has the role? With a list, one of them is enough.
     *
     * @param string|list<string> $roles
     */
    public function has_role(string|array $roles): bool
    {
        $names = $this->role_names();

        foreach ((array) $roles as $role) {
            if (in_array((string) $role, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /** Gives roles to the user, by name or model. Roles the user already has are kept. */
    public function assign_role(string|role ...$roles): static
    {
        [$type, $id] = $this->role_user_columns();

        $current = $this->role_ids();
        $insert  = role::db()->prepare('INSERT INTO role_user (role_id, user_type, user_id, created_at) VALUES (?, ?, ?, ?)');

        foreach ($roles as $role) {
            $roleId = $this->resolve_role($role)->{'id'};

            if (!in_array((string) $roleId, array_map('strval', $current), true)) {
                $insert->execute([$roleId, $type, $id, date('Y-m-d H:i:s')]);
                $current[] = $roleId;
            }
        }

        roles::flush_cache();

        return $this;
    }

    /** Takes roles off the user. A name that does not exist is ignored. */
    public function remove_role(string|role ...$roles): static
    {
        [$type, $id] = $this->role_user_columns();

        $delete = role::db()->prepare('DELETE FROM role_user WHERE role_id = ? AND user_type = ? AND user_id = ?');

        foreach ($roles as $role) {
            $model = $role instanceof role ? $role : role::named($role);

            if ($model !== null) {
                $delete->execute([$model->{'id'}, $type, $id]);
            }
        }

        roles::flush_cache();

        return $this;
    }

    /**
     * The user is left with exactly these roles.
     *
     * @param list<string|role> $roles
     */
    public function sync_roles(array $roles): static
    {
        [$type, $id] = $this->role_user_columns();

        // Check every name before changing anything: a wrong name must not leave the user with no role.
        $models = array_map(fn ($role) => $this->resolve_role($role), $roles);

        role::db()->prepare('DELETE FROM role_user WHERE user_type = ? AND user_id = ?')->execute([$type, $id]);

        if ($models !== []) {
            $this->assign_role(...$models);
        }

        roles::flush_cache();

        return $this;
    }

    /**
     * Permissions the roles grant (including the 'x.*' groups and '*').
     *
     * @return list<string>
     */
    public function role_permissions(): array
    {
        return roles::permissions_of($this);
    }

    /** @return list<int|string> */
    private function role_ids(): array
    {
        [$type, $id] = $this->role_user_columns();

        $statement = role::db()->prepare('SELECT role_id FROM role_user WHERE user_type = ? AND user_id = ?');
        $statement->execute([$type, $id]);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array{0: string, 1: string} */
    private function role_user_columns(): array
    {
        $columns = roles::user_columns($this);

        if ($columns === null) {
            throw new \LogicException('Salve o usuário antes de mexer nos papéis dele.');
        }

        return $columns;
    }

    private function resolve_role(string|role $role): role
    {
        if ($role instanceof role) {
            return $role;
        }

        $model = role::named($role);

        if ($model === null) {
            throw new \InvalidArgumentException("Papel não encontrado: [{$role}]. Crie com role::create(['name' => '{$role}']).");
        }

        return $model;
    }
}
