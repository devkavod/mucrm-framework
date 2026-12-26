<?php

namespace MUCRM\engine\console;

/**
 * Base for the commands you create for php mucrm (app/console/commands and app/modules/{module}/commands).
 *
 *   class import_customers_command extends command
 *   {
 *       protected string $name        = 'customers:import';
 *       protected string $description = 'Imports the customer spreadsheet (CSV)';
 *
 *       // In order: name => description. '?' at the end = optional.
 *       protected array $arguments = ['file' => 'Path to the CSV'];
 *
 *       // name => description. '=' at the end = takes a value (--limit=500).
 *       protected array $options = [
 *           'dry-run' => 'Only checks the spreadsheet, writes nothing',
 *           'limit='  => 'Maximum number of rows',
 *       ];
 *
 *       public function handle(): int
 *       {
 *           $file = $this->argument('file');
 *
 *           if ($this->option('dry-run')) { ... }
 *
 *           $this->line('Customers imported: 120');
 *
 *           return self::SUCCESS;
 *       }
 *   }
 *
 *   php mucrm customers:import customers.csv --dry-run --limit=500
 *   php mucrm customers:import --help
 *
 * The command shows up in "php mucrm" with no argument. With schedule(), cron:run puts the
 * command on the queue at that time (the worker runs it, with retries and failures like a job).
 */
abstract class command
{
    public const SUCCESS = 0;
    public const FAILURE = 1;

    /** Exit code for a wrong argument or option (the usage is shown). */
    public const INVALID = 2;

    /** CLI name: lowercase letters, numbers and '-', in groups separated by ':' (customers:import). */
    protected string $name = '';

    /** One line, shown in "php mucrm" and in --help. */
    protected string $description = '';

    /** @var array<string, string> argument => description; '?' at the end of the name = optional. */
    protected array $arguments = [];

    /** @var array<string, string> option => description; '=' at the end of the name = takes a value. */
    protected array $options = [];

    /** @var array<string, string|null> argument => value given */
    private array $argumentValues = [];

    /** @var array<string, string|bool|null> option => value given */
    private array $optionValues = [];

    private ?output $out = null;

    /** The command's work. Returns the exit code (self::SUCCESS, self::FAILURE). */
    abstract public function handle(): int;

    /**
     * When to run by itself ('0 2 * * *', '@daily'): cron:run puts the command on the queue at that
     * time. null = only runs when called.
     */
    public function schedule(): ?string
    {
        return null;
    }

    /**
     * Arguments used when the command runs from the schedule.
     *
     * @return list<string> As on the terminal: ['report.csv', '--month=previous'].
     */
    public function scheduled_arguments(): array
    {
        return [];
    }

    /**
     * Time limit, in seconds, when the command runs from the schedule. 0 = no limit.
     */
    public function scheduled_timeout(): int
    {
        return 0;
    }

    /** Returns the command name. */
    public function name(): string
    {
        return $this->name;
    }

    /** Returns the command description. */
    public function description(): string
    {
        return $this->description;
    }

    /**
     * Called by the application: reads the arguments, checks them and calls handle().
     *
     * @param list<string> $argv CLI format: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    final public function execute(array $argv, output $out): int
    {
        $this->out = $out;

        $words = array_values(array_map('strval', array_slice($argv, 2)));

        if (in_array('--help', $words, true) || in_array('-h', $words, true)) {
            $this->usage();

            return self::SUCCESS;
        }

        $problem = $this->parse($words);

        if ($problem !== null) {
            $this->error($problem);
            $this->error('');
            $this->usage(true);

            return self::INVALID;
        }

        return $this->handle();
    }

    // To use inside handle()

    /** Returns the value of an argument (null if it is optional and was not given). */
    public function argument(string $name): ?string
    {
        if (!array_key_exists($name, $this->argumentValues)) {
            throw new \InvalidArgumentException("Argument [{$name}] is not declared in \$arguments.");
        }

        return $this->argumentValues[$name];
    }

    /**
     * Returns all the arguments: name => value.
     *
     * @return array<string, string|null>
     */
    public function arguments(): array
    {
        return $this->argumentValues;
    }

    /**
     * Returns the value of an option. Without a value (--dry-run): true or false. With a value
     * ('limit='): the text, or null when it was not given.
     */
    public function option(string $name): string|bool|null
    {
        if (!array_key_exists($name, $this->optionValues)) {
            throw new \InvalidArgumentException("Option [--{$name}] is not declared in \$options.");
        }

        return $this->optionValues[$name];
    }

    /**
     * Returns all the options: name => value.
     *
     * @return array<string, string|bool|null>
     */
    public function options(): array
    {
        return $this->optionValues;
    }

    /** Prints a line. */
    public function line(string $text = ''): void
    {
        $this->output()->line($text);
    }

    /** Prints an error line. */
    public function error(string $text): void
    {
        $this->output()->error($text);
    }

    /**
     * Prints a table with aligned columns.
     *
     * @param list<string>             $headers
     * @param list<array<int, mixed>>  $rows
     */
    public function table(array $headers, array $rows): void
    {
        $rows   = array_map(static fn (array $row): array => array_map(static fn ($cell): string => (string) $cell, array_values($row)), $rows);
        $widths = array_map('mb_strlen', $headers);

        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen($cell));
            }
        }

        $format = static function (array $cells) use ($widths): string {
            $parts = [];

            foreach ($widths as $i => $width) {
                $cell    = (string) ($cells[$i] ?? '');
                $parts[] = $cell . str_repeat(' ', $width - mb_strlen($cell));
            }

            return rtrim(implode('  ', $parts));
        };

        $this->line($format($headers));
        $this->line($format(array_map(static fn (int $width): string => str_repeat('-', $width), $widths)));

        foreach ($rows as $row) {
            $this->line($format($row));
        }
    }

    /**
     * Runs another command (framework or app) with the same output.
     *
     *   $this->call('customers:import', ['customers.csv', '--dry-run']);
     *
     * @param list<string> $arguments
     */
    public function call(string $command, array $arguments = []): int
    {
        return (new application())->run(['mucrm', $command, ...array_map('strval', $arguments)], $this->output());
    }

    /**
     * Returns the usage line: "php mucrm customers:import <file> [<month>] [--dry-run] [--limit=]".
     */
    public function synopsis(): string
    {
        $parts = ['php mucrm', $this->name];

        foreach (array_keys($this->arguments) as $declared) {
            [$name, $optional] = self::argument_spec($declared);
            $parts[]           = $optional ? "[<{$name}>]" : "<{$name}>";
        }

        foreach (array_keys($this->options) as $declared) {
            [$name, $takesValue] = self::option_spec($declared);
            $parts[]             = $takesValue ? "[--{$name}=]" : "[--{$name}]";
        }

        return implode(' ', $parts);
    }

    private function usage(bool $asError = false): void
    {
        $write = $asError ? $this->error(...) : $this->line(...);

        $write($this->name . ($this->description !== '' ? ' — ' . $this->description : ''));
        $write('');
        $write('Usage: ' . $this->synopsis());

        $rows = [];

        foreach ($this->arguments as $declared => $text) {
            $rows['Arguments'][self::argument_spec($declared)[0]] = $text;
        }

        foreach ($this->options as $declared => $text) {
            [$name, $takesValue] = self::option_spec($declared);

            $rows['Options']['--' . $name . ($takesValue ? '=' : '')] = $text;
        }

        $rows['Options']['--help'] = 'Shows this help';

        foreach ($rows as $title => $items) {
            $width = max(array_map('mb_strlen', array_keys($items)));
            $write('');
            $write($title . ':');

            foreach ($items as $label => $text) {
                $write('  ' . $label . str_repeat(' ', $width - mb_strlen((string) $label)) . '  ' . $text);
            }
        }
    }

    /**
     * Separates the arguments from the options. Returns the error message, or null when all is right.
     *
     * @param list<string> $words
     */
    private function parse(array $words): ?string
    {
        $declaredOptions = [];

        foreach (array_keys($this->options) as $declared) {
            [$name, $takesValue]       = self::option_spec($declared);
            $declaredOptions[$name]    = $takesValue;
            $this->optionValues[$name] = $takesValue ? null : false;
        }

        $positionals = [];
        $onlyValues  = false;

        foreach ($words as $word) {
            // After "--", everything is an argument (a file named "--test.csv").
            if (!$onlyValues && $word === '--') {
                $onlyValues = true;

                continue;
            }

            if ($onlyValues || !str_starts_with($word, '--')) {
                $positionals[] = $word;

                continue;
            }

            $body  = substr($word, 2);
            $equal = strpos($body, '=');
            $name  = $equal === false ? $body : substr($body, 0, $equal);

            if (!array_key_exists($name, $declaredOptions)) {
                return "Unknown option: --{$name}";
            }

            if ($declaredOptions[$name]) {
                if ($equal === false) {
                    return "The option --{$name} takes a value: --{$name}=...";
                }

                $this->optionValues[$name] = substr($body, $equal + 1);

                continue;
            }

            if ($equal !== false) {
                return "The option --{$name} does not take a value.";
            }

            $this->optionValues[$name] = true;
        }

        $declaredArguments = array_keys($this->arguments);

        foreach ($declaredArguments as $index => $declared) {
            [$name, $optional] = self::argument_spec($declared);

            if (!array_key_exists($index, $positionals) && !$optional) {
                return "Missing argument <{$name}>.";
            }

            $this->argumentValues[$name] = $positionals[$index] ?? null;
        }

        if (count($positionals) > count($declaredArguments)) {
            $extra = implode(' ', array_slice($positionals, count($declaredArguments)));

            return "Unexpected argument: {$extra}";
        }

        return null;
    }

    /**
     * Reads 'month?' from $arguments.
     *
     * @return array{0: string, 1: bool} name and whether it is optional
     */
    private static function argument_spec(string $declared): array
    {
        return str_ends_with($declared, '?') ? [substr($declared, 0, -1), true] : [$declared, false];
    }

    /**
     * Reads 'limit=' from $options.
     *
     * @return array{0: string, 1: bool} name and whether it takes a value
     */
    private static function option_spec(string $declared): array
    {
        return str_ends_with($declared, '=') ? [substr($declared, 0, -1), true] : [$declared, false];
    }

    private function output(): output
    {
        return $this->out ??= output::cli();
    }
}
