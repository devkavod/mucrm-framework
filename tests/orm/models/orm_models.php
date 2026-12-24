<?php

/**
 * Models usados pelos testes de relacionamentos do ORM.
 * Carregado por orm_case (vários models em um arquivo, fora do PSR-4).
 */

namespace MUCRM\Tests\orm\models;

use MUCRM\engine\eloquent\model;

class orm_user extends model
{
    protected string $table = 'users';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function posts()
    {
        return $this->has_many(orm_post::class, 'user_id', 'id');
    }

    public function profile()
    {
        return $this->has_one(orm_profile::class, 'user_id', 'id');
    }

    public function roles()
    {
        return $this->belongs_to_many(orm_role::class, 'role_user', 'user_id', 'role_id');
    }

    /** Método comum (não é relação): __isset não deve tratá-lo como relação. */
    public function display_name(): string
    {
        return strtoupper((string) ($this->attributes['name'] ?? ''));
    }
}

class orm_user_allow_lazy extends orm_user
{
    protected array $allowLazy = ['posts'];
}

class orm_user_strict extends orm_user
{
    protected bool $preventLazyLoading = true;
}

class orm_user_hidden extends orm_user
{
    protected $hidden = ['posts'];
}

class orm_profile extends model
{
    protected string $table = 'profiles';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function user()
    {
        return $this->belongs_to(orm_user::class, 'user_id', 'id');
    }
}

class orm_post extends model
{
    protected string $table = 'posts';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function user()
    {
        return $this->belongs_to(orm_user::class, 'user_id', 'id');
    }

    public function comments()
    {
        return $this->has_many(orm_comment::class, 'post_id', 'id');
    }
}

class orm_comment extends model
{
    protected string $table = 'comments';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function post()
    {
        return $this->belongs_to(orm_post::class, 'post_id', 'id');
    }
}

class orm_role extends model
{
    protected string $table = 'roles';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function users()
    {
        return $this->belongs_to_many(orm_user::class, 'role_user', 'role_id', 'user_id');
    }
}

/** Chaves texto: AccountID com collation NOCASE (como SQL Server/MySQL *_ci). */
class orm_account extends model
{
    protected string $table = 'accounts';
    protected string $primaryKey = 'account_code';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function contacts()
    {
        return $this->has_many(orm_contact::class, 'AccountID', 'account_code');
    }

    public function contacts_binary()
    {
        return $this->has_many(orm_contact_binary::class, 'AccountID', 'account_code');
    }

    public function contacts_padded()
    {
        return $this->has_many(orm_contact_padded::class, 'AccountID', 'account_code');
    }
}

class orm_contact extends model
{
    protected string $table = 'contacts';
    protected string $primaryKey = 'Name';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function account()
    {
        return $this->belongs_to(orm_account::class, 'AccountID', 'account_code');
    }
}

/** Mesma tabela de contatos, coluna com comparação binária (case-sensitive). */
class orm_contact_binary extends model
{
    protected string $table = 'contacts_binary';
    protected string $primaryKey = 'Name';
    protected bool $timestamps = false;
    protected array $guarded = [];
}

/** Coluna que ignora espaços à direita (como CHAR(10) no SQL Server). */
class orm_contact_padded extends model
{
    protected string $table = 'contacts_padded';
    protected string $primaryKey = 'Name';
    protected bool $timestamps = false;
    protected array $guarded = [];
}
