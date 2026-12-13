<?php

namespace MUCRM\engine\audit;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\prunable;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\clock;
use MUCRM\engine\support\request;
use MUCRM\engine\support\request_context;

/**
 * Uma linha da trilha de auditoria (tabela audits): quem mudou o quê, quando e de onde.
 *
 * As linhas são gravadas pela trait auditable; o app só lê:
 *
 *   foreach ($cliente->audits as $audit) {
 *       $audit->event;          // created, updated, deleted, restored, anonymized
 *       $audit->changes();      // ['limite_credito' => ['antes' => '5000.00', 'depois' => '7500.00']]
 *       $audit->user;           // quem fez (o model do usuário), ou null
 *       $audit->ip;             // IP real (respeita os proxies confiáveis)
 *       $audit->request_id;     // o mesmo do log daquela requisição
 *       $audit->created_at;
 *   }
 *
 * A tabela vem de php mucrm publish:audits (migration). Em config/system.php:
 *
 *   'audit' => [
 *       'connection'     => null,  // banco da tabela audits; null = o padrão
 *       'retention_days' => null,  // o model:prune apaga as mais velhas; null = guarda sempre
 *   ],
 *
 * Fora de uma requisição (comando, job), o autor vem de audit::as_user() ou de
 * audit::resolve_user_using(); sem eles fica null.
 */
class audit extends model
{
    use prunable;

    /** Valor que substitui um dado pessoal apagado pela anonimização. */
    public const ANONYMIZED = '[anonimizado]';

    /** Valor gravado no lugar de um campo com cast encrypted: mostra que mudou sem expor. */
    public const ENCRYPTED = '[cifrado]';

    protected string $table = 'audits';

    protected bool $timestamps = false;

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    /** true dentro de audit::without_auditing(). */
    private static bool $paused = false;

    /** Autor fixado por audit::as_user() (comando, job). */
    private static ?object $actingUser = null;

    /** true enquanto audit::as_user() estiver ativo (o autor pode ser null de propósito). */
    private static bool $actingSet = false;

    /** @var (callable(): ?object)|null */
    private static $userResolver = null;

    public function __construct(array $attributes = [], bool $exists = false)
    {
        // A tabela pode ficar em outro banco (config system.audit.connection).
        $connection = function_exists('config') ? config('system.audit.connection') : null;

        if (is_string($connection) && $connection !== '') {
            $this->connection = $connection;
        }

        parent::__construct($attributes, $exists);
    }

    /** O registro auditado (cliente, pedido...). */
    public function auditable()
    {
        return $this->morph_to('auditable');
    }

    /** Quem fez a alteração, ou null (comando, job, sistema). */
    public function user()
    {
        return $this->morph_to('user');
    }

    /**
     * Campos alterados, com o antes e o depois.
     *
     * @return array<string, array{antes: mixed, depois: mixed}>
     */
    public function changes(): array
    {
        $old = is_array($this->old_values) ? $this->old_values : [];
        $new = is_array($this->new_values) ? $this->new_values : [];

        $changes = [];

        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $field) {
            $changes[$field] = [
                'antes'  => $old[$field] ?? null,
                'depois' => $new[$field] ?? null,
            ];
        }

        return $changes;
    }

    /**
     * Grava uma linha de auditoria para o model. Usado pela trait auditable e pela
     * anonimização; o app normalmente não chama.
     *
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     */
    public static function record(model $model, string $event, ?array $old, ?array $new): ?self
    {
        if (self::$paused) {
            return null;
        }

        $user = self::current_user();

        $audit = new static();
        $audit->force_fill([
            'auditable_type' => $model->get_morph_class(),
            'auditable_id'   => (string) $model->{$model->get_primary_key()},
            'event'          => $event,
            'old_values'     => $old === [] ? null : $old,
            'new_values'     => $new === [] ? null : $new,
            'user_type'      => $user ? self::user_type($user) : null,
            'user_id'        => $user ? self::user_key($user) : null,
            'ip'             => self::current_ip(),
            'request_id'     => request_context::id(),
            'created_at'     => clock::format('Y-m-d\TH:i:s'),
        ]);
        $audit->save();

        return $audit;
    }

    /**
     * Roda o callback sem gravar auditoria (importação em massa, correção de sistema).
     *
     *   audit::without_auditing(fn () => $cliente->save());
     */
    public static function without_auditing(callable $callback): mixed
    {
        $previous     = self::$paused;
        self::$paused = true;

        try {
            return $callback();
        } finally {
            self::$paused = $previous;
        }
    }

    /** Indica se a gravação está pausada (dentro de without_auditing). */
    public static function paused(): bool
    {
        return self::$paused;
    }

    /**
     * Roda o callback com um autor fixo: um comando ou job que age em nome de alguém.
     *
     *   audit::as_user($operador, fn () => $importacao->processar());
     */
    public static function as_user(?object $user, callable $callback): mixed
    {
        $previousUser = self::$actingUser;
        $previousSet  = self::$actingSet;

        self::$actingUser = $user;
        self::$actingSet  = true;

        try {
            return $callback();
        } finally {
            self::$actingUser = $previousUser;
            self::$actingSet  = $previousSet;
        }
    }

    /**
     * Troca a forma de descobrir o autor (outro guard, usuário do job). null volta ao padrão.
     *
     * @param (callable(): ?object)|null $resolver
     */
    public static function resolve_user_using(?callable $resolver): void
    {
        self::$userResolver = $resolver;
    }

    /**
     * Autor da alteração: as_user(), o resolver do app, o usuário do token da API ou
     * o usuário logado na sessão. Fora de uma requisição, null.
     */
    public static function current_user(): ?object
    {
        if (self::$actingSet) {
            return self::$actingUser;
        }

        if (self::$userResolver !== null) {
            $user = (self::$userResolver)();

            return is_object($user) ? $user : null;
        }

        if (!self::in_request()) {
            return null;
        }

        $apiUser = request::current()->api_user();

        if ($apiUser !== null) {
            return $apiUser;
        }

        // Só consulta a sessão se ela já existe: auditar não abre sessão.
        if (isset($_SESSION) && is_array($_SESSION) && isset($_SESSION['user_id'])) {
            $user = \MUCRM\engine\support\auth\auth::user('user');

            return is_object($user) ? $user : null;
        }

        return null;
    }

    /**
     * Troca, nas auditorias do registro, os valores dos campos pelo marcador de
     * anonimizado. Sem $fields, troca todos. Devolve quantas linhas mudaram.
     *
     * @param list<string>|null $fields
     */
    public static function scrub(model $model, ?array $fields = null): int
    {
        $rows = static::query()
            ->where('auditable_type', $model->get_morph_class())
            ->where('auditable_id', (string) $model->{$model->get_primary_key()})
            ->get();

        $changed = 0;

        foreach ($rows as $row) {
            $old = self::scrub_values($row->old_values, $fields);
            $new = self::scrub_values($row->new_values, $fields);

            if ($old === $row->old_values && $new === $row->new_values) {
                continue;
            }

            $row->old_values = $old;
            $row->new_values = $new;
            $row->save();
            $changed++;
        }

        return $changed;
    }

    /**
     * O model:prune apaga as auditorias mais velhas que system.audit.retention_days.
     * Sem prazo configurado, nada é apagado.
     */
    public function prunable(): builder
    {
        $days = self::retention_days();

        if ($days === null) {
            return static::query()->where_raw('1 = 0');
        }

        return static::query()->where('created_at', '<', date('Y-m-d\TH:i:s', clock::now() - $days * 86400));
    }

    /** Prazo de guarda das auditorias, em dias, ou null (para sempre). */
    public static function retention_days(): ?int
    {
        $days = function_exists('config') ? config('system.audit.retention_days') : null;

        return is_numeric($days) && (int) $days > 0 ? (int) $days : null;
    }

    /**
     * @param mixed             $values
     * @param list<string>|null $fields
     * @return mixed
     */
    private static function scrub_values($values, ?array $fields)
    {
        if (!is_array($values)) {
            return $values;
        }

        foreach ($values as $field => $value) {
            if ($fields === null || in_array($field, $fields, true)) {
                $values[$field] = self::ANONYMIZED;
            }
        }

        return $values;
    }

    /** Há uma requisição HTTP neste processo (ou uma do test_case)? */
    private static function in_request(): bool
    {
        return PHP_SAPI !== 'cli' || kernel::running_in_process();
    }

    private static function current_ip(): ?string
    {
        if (!self::in_request()) {
            return null;
        }

        $ip = request::current()->ip();

        return $ip !== '' ? $ip : null;
    }

    private static function user_type(object $user): string
    {
        return $user instanceof model ? $user->get_morph_class() : get_class($user);
    }

    private static function user_key(object $user): ?string
    {
        if ($user instanceof model) {
            $key = $user->{$user->get_primary_key()};

            return $key === null ? null : (string) $key;
        }

        return isset($user->id) ? (string) $user->id : null;
    }
}
