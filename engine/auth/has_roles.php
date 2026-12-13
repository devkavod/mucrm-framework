<?php

namespace MUCRM\engine\auth;

/**
 * Papéis do usuário (tabela role_user). Use no model do login:
 *
 *   class user extends model
 *   {
 *       use has_roles;
 *   }
 *
 *   $user->assign_role('supervisor-vendas', 'financeiro');
 *   $user->remove_role('financeiro');
 *   $user->sync_roles(['supervisor-vendas']);        // fica só com estes
 *   $user->has_role('supervisor-vendas');            // true
 *   $user->has_role(['financeiro', 'diretoria']);    // algum deles?
 *   $user->roles();                                  // os models role
 *   $user->role_names();                             // ['supervisor-vendas']
 *
 * Com a trait, can('invoice.approve') consulta os papéis quando a permissão não tem
 * closure em app/permissions.php. A closure continua vencendo, inclusive o '*'.
 *
 * O vínculo guarda o tipo do usuário (apelido do morph_map ou a classe) e o id: o
 * mesmo papel serve para o user do site e para o admin de outro guard.
 */
trait has_roles
{
    /**
     * Os papéis do usuário.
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

    /** @return list<string> Nomes dos papéis, em ordem. */
    public function role_names(): array
    {
        return array_map(static fn (role $role): string => (string) $role->name, $this->roles());
    }

    /**
     * Tem o papel? Com uma lista, basta um deles.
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

    /** Dá papéis ao usuário (pelo nome ou o model). Os que ele já tem ficam. */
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

    /** Tira papéis do usuário. Nome que não existe é ignorado. */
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
     * O usuário fica exatamente com estes papéis.
     *
     * @param list<string|role> $roles
     */
    public function sync_roles(array $roles): static
    {
        [$type, $id] = $this->role_user_columns();

        // Confere todos antes de mexer: um nome errado não deixa o usuário sem papel.
        $models = array_map(fn ($role) => $this->resolve_role($role), $roles);

        role::db()->prepare('DELETE FROM role_user WHERE user_type = ? AND user_id = ?')->execute([$type, $id]);

        if ($models !== []) {
            $this->assign_role(...$models);
        }

        roles::flush_cache();

        return $this;
    }

    /**
     * Permissões que os papéis dão (com os grupos 'x.*' e '*').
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
