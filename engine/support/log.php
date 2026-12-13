<?php

namespace MUCRM\engine\support;

use DateTimeInterface;
use JsonSerializable;
use Throwable;

/**
 * Log do framework e da aplicação.
 *
 *   log::info('Pedido criado', ['order_id' => 981]);
 *   log::channel('billing')->error('Gateway recusou', ['invoice_id' => 77]);
 *
 * Níveis do PSR-3, do menor para o maior: debug, info, notice, warning, error,
 * critical, alert, emergency. O que fica abaixo de system.log.level não é gravado.
 *
 * Configuração (config/system.php, chave log; tudo opcional):
 *
 *   'log' => [
 *       'driver' => 'file',     // file: storage/logs/{canal}.log
 *                               // daily: storage/logs/{canal}-2026-12-13.log, apagando os de mais de 'days' dias
 *                               // stderr: saída de erro do processo (contêiner, Kubernetes)
 *       'level'  => 'debug',    // nível mínimo
 *       'format' => 'line',     // line: [2026-12-13T10:00:00] ERROR: mensagem {"contexto":1}
 *                               // json: um objeto por linha (Datadog, ELK, Loki)
 *       'days'   => 14,         // retenção do daily (0 = não apaga)
 *       'redact' => ['password', 'token', ...],  // chaves do contexto gravadas como ***
 *   ]
 *
 * Toda linha leva request_id, trace_id e user_id quando existirem.
 */
class log
{
    /** Canal padrão do framework. */
    public const DEFAULT_CHANNEL = 'mucrm';

    /**
     * Níveis do PSR-3 e o peso de cada um (o mesmo do Monolog).
     */
    public const LEVELS = [
        'debug'     => 100,
        'info'      => 200,
        'notice'    => 250,
        'warning'   => 300,
        'error'     => 400,
        'critical'  => 500,
        'alert'     => 550,
        'emergency' => 600,
    ];

    /**
     * Chaves sensíveis padrão: um item da lista basta estar contido no nome da chave
     * (password pega new_password e password_confirmation).
     */
    public const DEFAULT_REDACT = [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'cpf',
        'card',
        'cvv',
    ];

    /** Texto gravado no lugar de um valor sensível. */
    public const REDACTED = '***';

    /** Canal ativo para chamadas estáticas diretas. */
    private static string $defaultChannel = self::DEFAULT_CHANNEL;

    /** @var array<string, log_writer> */
    private static array $writers = [];

    /** @var resource|null Saída do driver stderr trocada nos testes. */
    private static $stderr = null;

    /**
     * Retorna um writer fluente para o canal informado.
     *
     * Uso: log::channel('admin')->info('Painel acessado');
     */
    public static function channel(string $channel): log_writer
    {
        $channel = self::sanitize_channel($channel);

        if (!isset(self::$writers[$channel])) {
            self::$writers[$channel] = new log_writer($channel);
        }

        return self::$writers[$channel];
    }

    /**
     * Sanitiza o nome do canal para uso em filesystem.
     */
    private static function sanitize_channel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        $channel = preg_replace('/[^a-z0-9_\-]/', '_', $channel) ?: self::DEFAULT_CHANNEL;

        return $channel === '' ? self::DEFAULT_CHANNEL : $channel;
    }

    /**
     * Escreve uma entrada no canal default.
     *
     * @param string $level   Nível do PSR-3 (debug ... emergency).
     * @param string $message Mensagem descritiva do evento.
     * @param array  $context Dados adicionais (opcional).
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        self::channel(self::$defaultChannel)->write($level, $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function notice(string $message, array $context = []): void
    {
        self::write('notice', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::write('critical', $message, $context);
    }

    public static function alert(string $message, array $context = []): void
    {
        self::write('alert', $message, $context);
    }

    public static function emergency(string $message, array $context = []): void
    {
        self::write('emergency', $message, $context);
    }

    // ─── Configuração ────────────────────────────────────────────────────────

    /**
     * Configuração do log com os padrões aplicados (file, debug, line, 14 dias).
     *
     * @return array{driver: string, level: string, format: string, days: int, redact: list<string>}
     */
    public static function settings(): array
    {
        $config = function_exists('config') ? config('system.log') : null;
        $config = is_array($config) ? $config : [];

        $driver = strtolower(trim((string) ($config['driver'] ?? 'file')));
        $level  = strtolower(trim((string) ($config['level'] ?? 'debug')));
        $format = strtolower(trim((string) ($config['format'] ?? 'line')));
        $redact = $config['redact'] ?? self::DEFAULT_REDACT;

        return [
            'driver' => in_array($driver, ['file', 'daily', 'stderr'], true) ? $driver : 'file',
            'level'  => isset(self::LEVELS[$level]) ? $level : 'debug',
            'format' => $format === 'json' ? 'json' : 'line',
            'days'   => max(0, (int) ($config['days'] ?? 14)),
            'redact' => is_array($redact) ? array_values(array_map('strval', $redact)) : self::DEFAULT_REDACT,
        ];
    }

    /**
     * Peso do nível; um nome fora do PSR-3 conta como info.
     */
    public static function priority(string $level): int
    {
        return self::LEVELS[strtolower($level)] ?? self::LEVELS['info'];
    }

    // ─── Contexto ────────────────────────────────────────────────────────────

    /**
     * request_id, trace_id e user_id do ciclo atual, quando existirem.
     *
     * O user_id vem de request_context::set('user_id', ...) ou da sessão do guard
     * 'user', sem consultar o banco (o log não pode depender dele).
     *
     * @return array<string, string|int>
     */
    public static function ambient(): array
    {
        $ids = [];

        $requestId = request_context::id();

        if ($requestId !== null) {
            $ids['request_id'] = $requestId;
        }

        $span = class_exists(\MUCRM\engine\telemetry\tracer::class) ? \MUCRM\engine\telemetry\tracer::current() : null;

        if ($span !== null) {
            $ids['trace_id'] = $span->traceId;
        }

        $userId = request_context::get('user_id');

        if ($userId === null && session_status() === PHP_SESSION_ACTIVE) {
            $userId = $_SESSION['user_id'] ?? null;
        }

        if (is_int($userId) || (is_string($userId) && $userId !== '')) {
            $ids['user_id'] = $userId;
        }

        return $ids;
    }

    /**
     * Troca os valores das chaves sensíveis por ***, em qualquer profundidade.
     *
     * @param array<array-key, mixed> $context
     * @param list<string>|null       $keys Lista de chaves; null usa system.log.redact.
     * @return array<array-key, mixed>
     */
    public static function redact(array $context, ?array $keys = null): array
    {
        $keys ??= self::settings()['redact'];
        $keys = array_values(array_filter(array_map(
            static fn ($key): string => strtolower(trim((string) $key)),
            $keys
        )));

        return self::redact_level($context, $keys);
    }

    /**
     * @param array<array-key, mixed> $context
     * @param list<string>            $keys
     * @return array<array-key, mixed>
     */
    private static function redact_level(array $context, array $keys): array
    {
        foreach ($context as $name => $value) {
            if (is_string($name) && self::is_sensitive($name, $keys)) {
                $context[$name] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $context[$name] = self::redact_level($value, $keys);
            }
        }

        return $context;
    }

    /**
     * @param list<string> $keys
     */
    private static function is_sensitive(string $name, array $keys): bool
    {
        $name = strtolower($name);

        foreach ($keys as $key) {
            if (str_contains($name, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deixa o contexto pronto para JSON: exceção vira classe, mensagem, arquivo e linha;
     * data vira texto ISO; objeto com __toString vira texto; outros objetos, o nome da classe.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public static function normalize(array $context, int $depth = 0): array
    {
        foreach ($context as $name => $value) {
            $context[$name] = self::normalize_value($value, $depth);
        }

        return $context;
    }

    private static function normalize_value(mixed $value, int $depth): mixed
    {
        if ($depth > 8) {
            return '[profundidade máxima]';
        }

        return match (true) {
            is_array($value)                     => self::normalize($value, $depth + 1),
            $value instanceof Throwable          => [
                'class'   => get_class($value),
                'message' => $value->getMessage(),
                'file'    => $value->getFile(),
                'line'    => $value->getLine(),
            ],
            $value instanceof DateTimeInterface  => $value->format(DateTimeInterface::ATOM),
            $value instanceof JsonSerializable   => self::normalize_value($value->jsonSerialize(), $depth + 1),
            is_object($value) && method_exists($value, '__toString') => (string) $value,
            is_object($value)                    => '[' . get_class($value) . ']',
            is_resource($value)                  => '[resource]',
            default                              => $value,
        };
    }

    // ─── Saída stderr ────────────────────────────────────────────────────────

    /**
     * Grava no stderr do processo (ou na saída trocada por use_stderr_for_test).
     */
    public static function write_stderr(string $line): void
    {
        $stream = self::$stderr;

        if ($stream === null) {
            $stream = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
        }

        if (is_resource($stream)) {
            fwrite($stream, $line);
        }
    }

    /**
     * Testes: o driver stderr grava neste stream (php://memory, por exemplo); null volta ao real.
     *
     * @param resource|null $stream
     */
    public static function use_stderr_for_test($stream): void
    {
        self::$stderr = $stream;
    }
}
