<?php

namespace MUCRM\engine\support;

use DateTimeImmutable;

/**
 * Writes the log of one channel. Where and how it writes comes from system.log (see log).
 *
 *   driver file    storage/logs/{channel}.log
 *   driver daily   storage/logs/{channel}-YYYY-MM-DD.log, deleting those older than 'days'
 *   driver stderr  the error output of the process
 *
 *   format line    [2026-12-13T10:00:00] ERROR: message {"request_id":"..."}
 *   format json    {"timestamp":"...","level":"error","channel":"mucrm","message":"...","request_id":"...","context":{...}}
 */
class log_writer
{
    private string $channel;

    /**
     * Last day this process deleted old files, by folder and channel, so it does it once a day.
     *
     * @var array<string, string>
     */
    private static array $prunedOn = [];

    /** @param string $channel Channel name (file storage/logs/{channel}.log). */
    public function __construct(string $channel)
    {
        $this->channel = $channel;
    }

    /**
     * Writes a message, if its level is at or above the minimum in system.log.level.
     *
     * @param string $level   PSR-3 level (debug ... emergency).
     * @param string $message Message.
     * @param array  $context Extra data; sensitive keys become ***.
     */
    public function write(string $level, string $message, array $context = []): void
    {
        $settings = log::settings();
        $level    = strtolower($level);

        if (log::priority($level) < log::priority($settings['level'])) {
            return;
        }

        // Add request_id, trace_id, and user_id, keeping the ones the caller already gave.
        $context = log::redact(log::normalize($context + log::ambient()), $settings['redact']);

        $line = $settings['format'] === 'json'
            ? $this->json_line($level, $message, $context)
            : $this->text_line($level, $message, $context, $settings['driver'] === 'stderr');

        if ($settings['driver'] === 'stderr') {
            log::write_stderr($line);

            return;
        }

        if ($settings['driver'] === 'daily') {
            $this->append($this->daily_path(), $line);
            $this->prune_daily($settings['days']);

            return;
        }

        $this->append($this->path(), $line);
    }

    /** Details that only matter while you are looking for a problem. */
    public function debug(string $message, array $context = []): void
    {
        $this->write('debug', $message, $context);
    }

    /** Normal events (order created, user signed in). */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** Normal events that deserve attention. */
    public function notice(string $message, array $context = []): void
    {
        $this->write('notice', $message, $context);
    }

    /** Something unexpected that did not stop the work. */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /** Something failed, but the application keeps running. */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** An important part of the application failed. */
    public function critical(string $message, array $context = []): void
    {
        $this->write('critical', $message, $context);
    }

    /** Someone must act right away. */
    public function alert(string $message, array $context = []): void
    {
        $this->write('alert', $message, $context);
    }

    /** The application cannot be used. */
    public function emergency(string $message, array $context = []): void
    {
        $this->write('emergency', $message, $context);
    }

    // Formats

    /**
     * Builds the text line: [2026-12-13T10:00:00] ERROR: message {"context":1}
     * On stderr several channels share the same output: the channel name goes with it (mucrm.ERROR).
     */
    private function text_line(string $level, string $message, array $context, bool $withChannel): string
    {
        $label       = ($withChannel ? $this->channel . '.' : '') . strtoupper($level);
        $contextJson = $context !== [] ? self::json($context) : '';

        return sprintf('[%s] %s: %s %s', date('Y-m-d\TH:i:s'), $label, $message, $contextJson) . PHP_EOL;
    }

    /**
     * Builds the JSON line. request_id, trace_id, and user_id stay outside "context", so log
     * tools can search by them easily.
     */
    private function json_line(string $level, string $message, array $context): string
    {
        $record = [
            'timestamp' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.vP'),
            'level'     => $level,
            'channel'   => $this->channel,
            'message'   => $message,
        ];

        foreach (['request_id', 'trace_id', 'user_id'] as $key) {
            if (array_key_exists($key, $context)) {
                $record[$key] = $context[$key];
                unset($context[$key]);
            }
        }

        if ($context !== []) {
            $record['context'] = $context;
        }

        return self::json($record) . PHP_EOL;
    }

    private static function json(array $data): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

        return (string) json_encode($data, $flags);
    }

    // Files

    /**
     * Returns the project's storage/logs folder and creates it if it is missing.
     */
    private function directory(): string
    {
        // Root of the project, not of the framework (which may be inside vendor/).
        $root = \MUCRM\engine\core\kernel::base_path();
        $dir  = $root !== '' ? $root . '/storage/logs' : __DIR__ . '/../../../storage/logs';

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /**
     * Path of the log file (file driver).
     */
    private function path(): string
    {
        return $this->directory() . '/' . $this->channel . '.log';
    }

    /**
     * Path of today's log file (daily driver).
     */
    private function daily_path(): string
    {
        return $this->directory() . '/' . $this->channel . '-' . date('Y-m-d') . '.log';
    }

    private function append(string $path, string $line): void
    {
        file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Deletes the channel's old files: with 14 days, today's file and the 13 before it stay.
     * Runs once a day in each process.
     */
    private function prune_daily(int $days): void
    {
        if ($days <= 0) {
            return;
        }

        $dir   = $this->directory();
        $key   = $dir . '|' . $this->channel;
        $today = date('Y-m-d');

        if ((self::$prunedOn[$key] ?? null) === $today) {
            return;
        }

        self::$prunedOn[$key] = $today;

        $oldestKept = date('Y-m-d', strtotime($today . ' -' . ($days - 1) . ' days'));
        $pattern    = '/^' . preg_quote($this->channel, '/') . '-(\d{4}-\d{2}-\d{2})\.log$/';

        foreach (scandir($dir) ?: [] as $file) {
            if (preg_match($pattern, $file, $m) && $m[1] < $oldestKept) {
                @unlink($dir . '/' . $file);
            }
        }
    }

    /**
     * For tests: forgets that the old files were already deleted today.
     */
    public static function forget_pruning(): void
    {
        self::$prunedOn = [];
    }
}
