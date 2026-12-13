<?php

/**
 * Models dos testes de escopos, has_many_through, polimórficas e casts
 * encrypted/enum (tests/orm/scopes_relations_test.php).
 */

namespace MUCRM\Tests\orm\scoped;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\soft_deletes;
use MUCRM\engine\eloquent\model;

/** Empresa "logada" que o escopo global lê a cada consulta. */
final class tenant
{
    public static int $company = 1;
}

enum customer_status: string
{
    case active   = 'active';
    case inactive = 'inactive';
}

enum priority: int
{
    case low  = 1;
    case high = 2;
}

enum plain_kind
{
    case a;
}

class sc_customer extends model
{
    protected string $table = 'sc_customers';
    protected bool $timestamps = false;
    protected array $guarded = [];
    protected $casts = [
        'status'   => customer_status::class,
        'priority' => 'enum:' . priority::class,
        'document' => 'encrypted',
        'tags'     => 'encrypted:array',
    ];

    protected static function booted(): void
    {
        static::add_global_scope('company', fn (builder $q) => $q->where('company_id', tenant::$company));
    }

    public function scope_active(builder $query): void
    {
        $query->where('status', customer_status::active);
    }

    public function scope_segment(builder $query, string $segment): void
    {
        $query->where('segment', $segment);
    }

    /** Escopo protegido também vale. */
    protected function scope_named(builder $query, string ...$names): void
    {
        $query->where_in('name', $names);
    }

    /** Escopo que devolve outra coisa: o valor segue na cadeia. */
    public function scope_total_active(builder $query): int
    {
        return $query->where('status', 'active')->count();
    }

    public function invoices()
    {
        return $this->has_many(sc_invoice::class, 'customer_id', 'id');
    }

    public function attachments()
    {
        return $this->morph_many(sc_attachment::class, 'attachable');
    }

    public function logo()
    {
        return $this->morph_one(sc_attachment::class, 'attachable');
    }
}

class sc_invoice extends model
{
    use soft_deletes;

    protected string $table = 'sc_invoices';
    protected bool $timestamps = false;
    protected array $guarded = [];

    protected static function booted(): void
    {
        static::add_global_scope('company', fn (builder $q) => $q->where('company_id', tenant::$company));
    }

    public function scope_paid(builder $query): void
    {
        $query->where('status', 'paid');
    }

    public function customer()
    {
        return $this->belongs_to(sc_customer::class, 'customer_id', 'id');
    }

    public function attachments()
    {
        return $this->morph_many(sc_attachment::class, 'attachable');
    }
}

class sc_attachment extends model
{
    protected string $table = 'sc_attachments';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function attachable()
    {
        return $this->morph_to('attachable');
    }
}

class sc_department extends model
{
    protected string $table = 'sc_departments';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function time_entries()
    {
        return $this->has_many_through(sc_time_entry::class, sc_employee::class, 'department_id', 'employee_id');
    }

    public function entries_by_code()
    {
        // Chaves fora do padrão: departments.code → employees.dept_code; employees.badge → time_entries.badge.
        return $this->has_many_through(sc_time_entry::class, sc_employee::class, 'dept_code', 'badge', 'code', 'badge');
    }
}

class sc_employee extends model
{
    use soft_deletes;

    protected string $table = 'sc_employees';
    protected bool $timestamps = false;
    protected array $guarded = [];
}

class sc_time_entry extends model
{
    protected string $table = 'sc_time_entries';
    protected bool $timestamps = false;
    protected array $guarded = [];
}

/** Escopo inválido: tenta JOIN. */
class sc_bad_scope extends model
{
    protected string $table = 'sc_customers';
    protected bool $timestamps = false;
    protected array $guarded = [];

    protected static function booted(): void
    {
        static::add_global_scope('join', fn (builder $q) => $q->join('sc_invoices', 'sc_invoices.customer_id', '=', 'sc_customers.id'));
    }
}

class sc_plain_enum extends model
{
    protected string $table = 'sc_customers';
    protected bool $timestamps = false;
    protected array $guarded = [];
    protected $casts = ['status' => plain_kind::class];
}

class sc_missing_enum extends model
{
    protected string $table = 'sc_customers';
    protected bool $timestamps = false;
    protected array $guarded = [];
    protected $casts = ['status' => 'enum:MUCRM\\Tests\\orm\\scoped\\does_not_exist'];
}
