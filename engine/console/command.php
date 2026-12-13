<?php

namespace MUCRM\engine\console;

/**
 * Base dos comandos do app no CLI (app/console/commands e app/modules/{modulo}/commands).
 *
 *   class import_customers_command extends command
 *   {
 *       protected string $name        = 'clientes:importar';
 *       protected string $description = 'Importa a planilha de clientes (CSV)';
 *
 *       // Na ordem: nome => descrição. '?' no fim = opcional.
 *       protected array $arguments = ['arquivo' => 'Caminho do CSV'];
 *
 *       // nome => descrição. '=' no fim = recebe valor (--limite=500).
 *       protected array $options = [
 *           'dry-run' => 'Só confere a planilha, não grava nada',
 *           'limite=' => 'Máximo de linhas',
 *       ];
 *
 *       public function handle(): int
 *       {
 *           $file = $this->argument('arquivo');
 *
 *           if ($this->option('dry-run')) { ... }
 *
 *           $this->line('Clientes importados: 120');
 *
 *           return self::SUCCESS;
 *       }
 *   }
 *
 *   php mucrm clientes:importar clientes.csv --dry-run --limite=500
 *   php mucrm clientes:importar --help
 *
 * O comando aparece no "php mucrm" sem argumento. Com schedule(), o cron:run põe o
 * comando na fila no horário (o worker roda, com tentativas e falhas como um job).
 */
abstract class command
{
    public const SUCCESS = 0;
    public const FAILURE = 1;

    /** Argumento ou opção errados (o uso é mostrado). */
    public const INVALID = 2;

    /** Nome no CLI: letras minúsculas, números e '-', em grupos separados por ':' (clientes:importar). */
    protected string $name = '';

    /** Uma linha, mostrada no "php mucrm" e no --help. */
    protected string $description = '';

    /** @var array<string, string> argumento => descrição; '?' no fim do nome = opcional. */
    protected array $arguments = [];

    /** @var array<string, string> opção => descrição; '=' no fim do nome = recebe valor. */
    protected array $options = [];

    /** @var array<string, string|null> */
    private array $argumentValues = [];

    /** @var array<string, string|bool|null> */
    private array $optionValues = [];

    private ?output $out = null;

    /** O trabalho do comando. Devolve o código de saída (self::SUCCESS, self::FAILURE). */
    abstract public function handle(): int;

    /**
     * Cron opcional ('0 2 * * *', '@daily'): o cron:run põe o comando na fila nesse
     * horário. null = só roda quando chamado.
     */
    public function schedule(): ?string
    {
        return null;
    }

    /**
     * Argumentos usados quando o comando roda pelo agendamento.
     *
     * @return list<string> Como no terminal: ['relatorio.csv', '--mes=anterior'].
     */
    public function scheduled_arguments(): array
    {
        return [];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    /**
     * Chamado pela application: lê os argumentos, confere e chama handle().
     *
     * @param list<string> $argv Formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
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

    // ------------------------------------------------------------------
    // Dentro do handle()
    // ------------------------------------------------------------------

    /** Valor do argumento (null se opcional e não informado). */
    public function argument(string $name): ?string
    {
        if (!array_key_exists($name, $this->argumentValues)) {
            throw new \InvalidArgumentException("Argumento [{$name}] não declarado em \$arguments.");
        }

        return $this->argumentValues[$name];
    }

    /** @return array<string, string|null> */
    public function arguments(): array
    {
        return $this->argumentValues;
    }

    /**
     * Opção sem valor: true/false. Opção com valor ('limite='): o texto ou null.
     */
    public function option(string $name): string|bool|null
    {
        if (!array_key_exists($name, $this->optionValues)) {
            throw new \InvalidArgumentException("Opção [--{$name}] não declarada em \$options.");
        }

        return $this->optionValues[$name];
    }

    /** @return array<string, string|bool|null> */
    public function options(): array
    {
        return $this->optionValues;
    }

    public function line(string $text = ''): void
    {
        $this->output()->line($text);
    }

    public function error(string $text): void
    {
        $this->output()->error($text);
    }

    /**
     * Tabela simples, alinhada por coluna.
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
     * Roda outro comando (do framework ou do app) com a mesma saída.
     *
     *   $this->call('clientes:importar', ['clientes.csv', '--dry-run']);
     *
     * @param list<string> $arguments
     */
    public function call(string $command, array $arguments = []): int
    {
        return (new application())->run(['mucrm', $command, ...array_map('strval', $arguments)], $this->output());
    }

    // ------------------------------------------------------------------

    /**
     * Linha de uso: "php mucrm clientes:importar <arquivo> [<mes>] [--dry-run] [--limite=]".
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
        $write('Uso: ' . $this->synopsis());

        $rows = [];

        foreach ($this->arguments as $declared => $text) {
            $rows['Argumentos'][self::argument_spec($declared)[0]] = $text;
        }

        foreach ($this->options as $declared => $text) {
            [$name, $takesValue] = self::option_spec($declared);

            $rows['Opções']['--' . $name . ($takesValue ? '=' : '')] = $text;
        }

        $rows['Opções']['--help'] = 'Mostra esta ajuda';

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
     * Separa argumentos e opções; devolve o erro em texto ou null.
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
            // Depois de "--", tudo é argumento (um arquivo chamado "--teste.csv").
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
                return "Opção desconhecida: --{$name}";
            }

            if ($declaredOptions[$name]) {
                if ($equal === false) {
                    return "A opção --{$name} recebe um valor: --{$name}=...";
                }

                $this->optionValues[$name] = substr($body, $equal + 1);

                continue;
            }

            if ($equal !== false) {
                return "A opção --{$name} não recebe valor.";
            }

            $this->optionValues[$name] = true;
        }

        $declaredArguments = array_keys($this->arguments);

        foreach ($declaredArguments as $index => $declared) {
            [$name, $optional] = self::argument_spec($declared);

            if (!array_key_exists($index, $positionals) && !$optional) {
                return "Falta o argumento <{$name}>.";
            }

            $this->argumentValues[$name] = $positionals[$index] ?? null;
        }

        if (count($positionals) > count($declaredArguments)) {
            $extra = implode(' ', array_slice($positionals, count($declaredArguments)));

            return "Argumento a mais: {$extra}";
        }

        return null;
    }

    /** @return array{0: string, 1: bool} nome e se é opcional */
    private static function argument_spec(string $declared): array
    {
        return str_ends_with($declared, '?') ? [substr($declared, 0, -1), true] : [$declared, false];
    }

    /** @return array{0: string, 1: bool} nome e se recebe valor */
    private static function option_spec(string $declared): array
    {
        return str_ends_with($declared, '=') ? [substr($declared, 0, -1), true] : [$declared, false];
    }

    private function output(): output
    {
        return $this->out ??= output::cli();
    }
}
