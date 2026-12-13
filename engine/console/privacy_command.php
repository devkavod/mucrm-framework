<?php

namespace MUCRM\engine\console;

use MUCRM\engine\privacy\privacy;
use MUCRM\engine\support\clock;

/**
 * Pedidos do titular (LGPD), pelos models com o contrato personal_data.
 *
 *   php mucrm privacy:export {titular} [--output=arquivo.json]
 *       Direito de acesso: grava o arquivo com os dados do titular. Padrão:
 *       storage/app/privacy/titular_{hash}_{data}.json (o nome não leva o CPF).
 *
 *   php mucrm privacy:anonymize {titular} [--force]
 *       Direito de eliminação: sem --force só lista o que seria anonimizado; com
 *       --force anonimiza, numa transação. Registros com retention_reason() ficam.
 *
 * {titular} é o que os models usam no of_subject(): CPF, e-mail, o id do cliente.
 */
final class privacy_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $command = (string) ($argv[1] ?? '');
        $usage   = $command === 'privacy:export'
            ? 'Uso: php mucrm privacy:export {titular} [--output=arquivo.json]'
            : 'Uso: php mucrm privacy:anonymize {titular} [--force]';

        $subject = null;
        $output  = null;
        $force   = false;

        foreach (array_slice($argv, 2) as $arg) {
            if ($command === 'privacy:anonymize' && $arg === '--force') {
                $force = true;
                continue;
            }

            if ($command === 'privacy:export' && preg_match('/^--output=(.+)$/', $arg, $m)) {
                $output = $m[1];
                continue;
            }

            if (!str_starts_with($arg, '--') && $subject === null && trim($arg) !== '') {
                $subject = trim($arg);
                continue;
            }

            $out->error("ERRO: argumento inesperado: {$arg}");
            $out->error($usage);

            return 1;
        }

        if ($subject === null) {
            $out->error('ERRO: informe o titular (CPF, e-mail ou o que os models usam em of_subject).');
            $out->error($usage);

            return 1;
        }

        if (privacy::models() === []) {
            $out->error('ERRO: nenhum model implementa personal_data (MUCRM\engine\privacy\personal_data).');

            return 1;
        }

        return $command === 'privacy:export'
            ? $this->export($subject, $output, $out)
            : $this->anonymize($subject, $force, $out);
    }

    private function export(string $subject, ?string $output, output $out): int
    {
        $data = privacy::export($subject);

        if ($data['dados'] === []) {
            $out->line('Nenhum dado encontrado para o titular.');

            return 0;
        }

        $file = $output ?? base_path(
            'storage/app/privacy/titular_' . substr(hash('sha256', $subject), 0, 12) . '_' . clock::format('Ymd_His') . '.json'
        );

        $dir = dirname($file);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $out->error("ERRO: não foi possível criar a pasta {$dir}");

            return 1;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (file_put_contents($file, $json . "\n") === false) {
            $out->error("ERRO: não foi possível gravar {$file}");

            return 1;
        }

        foreach ($data['dados'] as $model => $records) {
            $out->line('  ' . str_pad($model, 30) . ' ' . count($records) . (count($records) === 1 ? ' registro' : ' registros'));
        }

        $out->line();
        $out->line('Arquivo: ' . $file);

        return 0;
    }

    private function anonymize(string $subject, bool $force, output $out): int
    {
        $report = privacy::anonymize($subject, !$force);

        if ($report === []) {
            $out->line('Nenhum dado encontrado para o titular.');

            return 0;
        }

        $labels = [
            'anonymized' => 'anonimizado',
            'pending'    => 'será anonimizado',
            'kept'       => 'mantido',
        ];

        $counts = ['anonymized' => 0, 'pending' => 0, 'kept' => 0];

        foreach ($report as $line) {
            $counts[$line['status']]++;

            $text = '  ' . str_pad($line['model'] . ' #' . $line['id'], 30) . ' ' . $labels[$line['status']];

            if ($line['reason'] !== null) {
                $text .= ': ' . $line['reason'];
            }

            $out->line($text);
        }

        $out->line();

        if (!$force) {
            $out->line("{$counts['pending']} para anonimizar, {$counts['kept']} mantidos. Nada foi alterado: rode de novo com --force.");

            return 0;
        }

        $out->line("{$counts['anonymized']} anonimizados, {$counts['kept']} mantidos.");

        return 0;
    }
}
