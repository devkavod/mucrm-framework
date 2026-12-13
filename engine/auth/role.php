<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\eloquent\model;

/**
 * Um papel criado pelo admin da empresa (tabela roles), com as permissões dele
 * (tabela permission_role).
 *
 *   $supervisor = role::create(['name' => 'supervisor-vendas', 'description' => 'Supervisor de vendas']);
 *   $supervisor->give_permission('invoice.approve', 'customer.*');
 *   $supervisor->revoke_permission('customer.*');
 *   $supervisor->sync_permissions(['invoice.approve', 'invoice.view']);   // fica só com estas
 *   $supervisor->permission_names();                                      // ['invoice.approve', 'invoice.view']
 *
 *   $user->assign_role('supervisor-vendas');                              // trait has_roles
 *   can('invoice.approve');                                               // true, sem deploy
 *
 * Apagar o papel tira ele de todos os usuários. Cada mudança limpa o cache das
 * permissões (roles::flush_cache).
 */
class role extends model
{
    protected string $table = 'roles';

    protected $fillable = ['name', 'description'];

    protected static function booted(): void
    {
        // Papel apagado: sai dos usuários e leva as permissões junto.
        static::deleted(static function (role $role): void {
            $id = $role->{$role->get_primary_key()};

            foreach (['permission_role', 'role_user'] as $table) {
                static::db()->prepare("DELETE FROM {$table} WHERE role_id = ?")->execute([$id]);
            }

            roles::flush_cache();
        });

        // Trocar o nome muda o que has_role('...') responde.
        static::updated(static fn () => roles::flush_cache());
    }

    /** O papel pelo nome, ou null. */
    public static function named(string $name): ?static
    {
        return static::query()->where('name', $name)->first();
    }

    /**
     * Permissões do papel, em ordem.
     *
     * @return list<string>
     */
    public function permission_names(): array
    {
        $statement = static::db()->prepare('SELECT permission FROM permission_role WHERE role_id = ? ORDER BY permission');
        $statement->execute([$this->role_key()]);

        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Dá permissões ao papel (as que ele já tem ficam como estão). */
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

    /** Tira permissões do papel. */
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
     * O papel fica exatamente com estas permissões (a tela de "marcar o que pode").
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

    /** O papel libera a permissão? (nome exato, grupo 'x.*' ou '*') */
    public function grants(string $ability): bool
    {
        foreach ($this->permission_names() as $granted) {
            if (roles::grants($granted, $ability)) {
                return true;
            }
        }

        return false;
    }

    /** Conexão do model (a mesma das tabelas de papéis). */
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
