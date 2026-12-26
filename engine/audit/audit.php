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
 * One row of the change history (audits table): who changed what, when and from where.
 *
 * Rows are written by the auditable trait; the app only reads them:
 *
 *   foreach ($cliente->audits as $audit) {
 *       $audit->event;          // created, updated, deleted, restored, anonymized
 *       $audit->changes();      // ['limite_credito' => ['antes' => '5000.00', 'depois' => '7500.00']]
 *       $audit->user;           // who did it (the user model), or null
 *       $audit->ip;             // the visitor's IP, even behind a trusted proxy
 *       $audit->request_id;     // the same one as that request's log
 *       $audit->created_at;
 *   }
 *
 * The table comes from php mucrm publish:audits (migration). In config/system.php:
 *
 *   'audit' => [
 *       'connection'     => null,  // database of the audits table; null = the default
 *       'retention_days' => null,  // model:prune deletes the older ones; null = keep forever
 *   ],
 *
 * Outside a request (command, job), the author comes from audit::as_user() or
 * audit::resolve_user_using(); without those it stays null.
 */
class audit extends model
{
    use prunable;

    /** Value that replaces personal data removed by anonymization. */
    public const ANONYMIZED = '[anonimizado]';

    /** Stored in place of an encrypted field: shows that it changed without showing the value. */
    public const ENCRYPTED = '[cifrado]';

    protected string $table = 'audits';

    protected bool $timestamps = false;

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    /** true inside audit::without_auditing(). */
    private static bool $paused = false;

    /** Author set by audit::as_user() (command, job). */
    private static ?object $actingUser = null;

    /** true while audit::as_user() is active (the author may be null on purpose). */
    private static bool $actingSet = false;

    /** @var (callable(): ?object)|null Function that finds the author (see resolve_user_using()). */
    private static $userResolver = null;

    public function __construct(array $attributes = [], bool $exists = false)
    {
        // The table can live on another database (config system.audit.connection).
        $connection = function_exists('config') ? config('system.audit.connection') : null;

        if (is_string($connection) && $connection !== '') {
            $this->connection = $connection;
        }

        parent::__construct($attributes, $exists);
    }

    /** The audited record (customer, order...). */
    public function auditable()
    {
        return $this->morph_to('auditable');
    }

    /** Who made the change, or null (command, job, system). */
    public function user()
    {
        return $this->morph_to('user');
    }

    /**
     * Changed fields, with the value before and the value after.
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
     * Writes an audit row for the model. Used by the auditable trait and by
     * anonymization; the app usually does not call this.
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
     * Runs the callback without writing an audit (bulk import, system fix).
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

    /** Whether writing is paused (inside without_auditing). */
    public static function paused(): bool
    {
        return self::$paused;
    }

    /**
     * Runs the callback with a chosen author, for a command or job that works on someone's behalf.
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
     * Changes how the author is found (the job's user, for example). null goes back to the default.
     *
     * @param (callable(): ?object)|null $resolver
     */
    public static function resolve_user_using(?callable $resolver): void
    {
        self::$userResolver = $resolver;
    }

    /**
     * Author of the change. Looks, in this order, at: as_user(), the function given to
     * resolve_user_using(), the API token's user and the logged in user. Outside a request, null.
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

        // Only reads the session if it is already open: auditing never opens one.
        if (isset($_SESSION) && is_array($_SESSION) && isset($_SESSION['user_id'])) {
            $user = \MUCRM\engine\support\auth\auth::user('user');

            return is_object($user) ? $user : null;
        }

        return null;
    }

    /**
     * Replaces field values in this record's audits with '[anonimizado]'.
     * Without $fields, replaces all of them. Returns how many rows changed.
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
     * The rows that model:prune deletes: older than system.audit.retention_days.
     * Without that setting, nothing is deleted.
     */
    public function prunable(): builder
    {
        $days = self::retention_days();

        if ($days === null) {
            return static::query()->where_raw('1 = 0');
        }

        return static::query()->where('created_at', '<', date('Y-m-d\TH:i:s', clock::now() - $days * 86400));
    }

    /** How long audits are kept, in days, or null (forever). */
    public static function retention_days(): ?int
    {
        $days = function_exists('config') ? config('system.audit.retention_days') : null;

        return is_numeric($days) && (int) $days > 0 ? (int) $days : null;
    }

    /**
     * Replaces the values with '[anonimizado]', all of them or only those in $fields.
     *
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

    /** Is this process answering an HTTP request (or one simulated by a test)? */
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
