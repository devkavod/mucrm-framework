<?php

namespace MUCRM\Tests\audit\models;

use MUCRM\engine\audit\auditable;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\prunable;
use MUCRM\engine\eloquent\concerns\soft_deletes;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\privacy\personal_data;

enum au_status: string
{
    case active  = 'active';
    case blocked = 'blocked';
}

/** Quem faz as alterações (o usuário do sistema). */
class au_user extends model
{
    protected string $table = 'au_users';
    protected bool $timestamps = false;
}

/** Cliente: auditado e com dados pessoais (LGPD). */
class au_customer extends model implements personal_data
{
    use auditable;

    protected string $table = 'au_customers';

    protected $hidden = ['password'];

    protected array $auditExclude = ['last_seen'];

    protected $casts = [
        'document' => 'encrypted',
        'status'   => au_status::class,
    ];

    /** Campos alterados por um listener do app no updating (teste). */
    public static ?string $touchNotes = null;

    protected static function booted(): void
    {
        static::updating(static function (au_customer $customer): void {
            if (self::$touchNotes !== null) {
                $customer->notes = self::$touchNotes;
            }
        });
    }

    public static function of_subject(string $subject): iterable
    {
        return static::query()->where('cpf', $subject)->order_by('id')->get();
    }

    public function export_personal_data(): array
    {
        return [
            'nome'      => $this->name,
            'email'     => $this->email,
            'cpf'       => $this->cpf,
            'situacao'  => $this->status,
            'limite'    => $this->credit_limit,
        ];
    }

    public function anonymize(): void
    {
        $this->name  = 'Titular anonimizado';
        $this->email = null;
        $this->cpf   = null;
        $this->save();
    }
}

/** Nota fiscal: guarda o CPF por 5 anos (obrigação fiscal), não pode ser anonimizada antes. */
class au_invoice extends model implements personal_data
{
    use auditable;

    protected string $table = 'au_invoices';
    protected bool $timestamps = false;

    public static function of_subject(string $subject): iterable
    {
        return static::query()->where('customer_cpf', $subject)->order_by('id')->get();
    }

    public function export_personal_data(): array
    {
        return ['numero' => $this->number, 'cpf' => $this->customer_cpf, 'emitida_em' => $this->issued_at];
    }

    public function retention_reason(): ?string
    {
        return $this->issued_at >= '2022-01-01' ? 'nota fiscal: guarda de 5 anos (obrigação fiscal)' : null;
    }

    public function anonymize(): void
    {
        $this->customer_cpf = null;
        $this->save();
    }
}

/** Contato de prospecção: anonimizar é apagar. */
class au_lead extends model implements personal_data
{
    use auditable;

    protected string $table = 'au_leads';
    protected bool $timestamps = false;

    public static ?string $failWith = null;

    public static function of_subject(string $subject): iterable
    {
        return static::query()->where('cpf', $subject)->order_by('id')->get();
    }

    public function export_personal_data(): array
    {
        return ['nome' => $this->name, 'origem' => $this->source];
    }

    public function anonymize(): void
    {
        if (self::$failWith !== null) {
            throw new \RuntimeException(self::$failWith);
        }

        $this->delete();
    }
}

/** Pedido: auditado, soft delete e retenção (cancelados há mais de 30 dias saem). */
class au_order extends model
{
    use auditable;
    use soft_deletes;
    use prunable;

    protected string $table = 'au_orders';

    public function prunable(): builder
    {
        return static::query()->where('status', 'canceled')->where('updated_at', '<', '2026-01-01');
    }
}

/** Log de acesso: guarda de 180 dias, com o hook pruning(). */
class au_access_log extends model
{
    use prunable;

    protected string $table = 'au_access_logs';
    protected bool $timestamps = false;

    /** @var list<int> */
    public static array $pruned = [];

    public static bool $block = false;

    protected static function booted(): void
    {
        static::deleting(static fn () => self::$block ? false : null);
    }

    public function prunable(): builder
    {
        return static::query()->where('created_at', '<', '2026-06-01');
    }

    protected function pruning(): void
    {
        self::$pruned[] = (int) $this->id;
    }
}
