<?php

namespace MUCRM\engine\console;

use MUCRM\engine\privacy\privacy;
use MUCRM\engine\support\clock;

/**
 * Answers what a person can ask about their own data under the LGPD, the Brazilian data
 * protection law. Uses the models that implement personal_data.
 *
 *   php mucrm privacy:export {subject} [--output=file.json]
 *       The person asks for a copy of their data: writes it to a file. Default:
 *       storage/app/privacy/titular_{hash}_{date}.json (the name does not include the CPF).
 *
 *   php mucrm privacy:anonymize {subject} [--force]
 *       The person asks to be forgotten: replaces the data that identifies them. Without
 *       --force it only lists what would change; with --force it changes, and if one part
 *       fails nothing is changed. Records that must be kept (retention_reason()) stay.
 *
 * {subject} identifies the person, as the models expect in of_subject(): CPF, email, customer id.
 */
final class privacy_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $command = (string) ($argv[1] ?? '');
        $usage   = $command === 'privacy:export'
            ? 'Usage: php mucrm privacy:export {subject} [--output=file.json]'
            : 'Usage: php mucrm privacy:anonymize {subject} [--force]';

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

            $out->error("ERROR: unexpected argument: {$arg}");
            $out->error($usage);

            return 1;
        }

        if ($subject === null) {
            $out->error('ERROR: pass the subject (CPF, email, or whatever the models use in of_subject).');
            $out->error($usage);

            return 1;
        }

        if (privacy::models() === []) {
            $out->error('ERROR: no model implements personal_data (MUCRM\engine\privacy\personal_data).');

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
            $out->line('No data found for the subject.');

            return 0;
        }

        $file = $output ?? base_path(
            'storage/app/privacy/titular_' . substr(hash('sha256', $subject), 0, 12) . '_' . clock::format('Ymd_His') . '.json'
        );

        $dir = dirname($file);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $out->error("ERROR: could not create the folder {$dir}");

            return 1;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (file_put_contents($file, $json . "\n") === false) {
            $out->error("ERROR: could not write {$file}");

            return 1;
        }

        foreach ($data['dados'] as $model => $records) {
            $out->line('  ' . str_pad($model, 30) . ' ' . count($records) . (count($records) === 1 ? ' record' : ' records'));
        }

        $out->line();
        $out->line('File: ' . $file);

        return 0;
    }

    private function anonymize(string $subject, bool $force, output $out): int
    {
        $report = privacy::anonymize($subject, !$force);

        if ($report === []) {
            $out->line('No data found for the subject.');

            return 0;
        }

        $labels = [
            'anonymized' => 'anonymized',
            'pending'    => 'will be anonymized',
            'kept'       => 'kept',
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
            $out->line("{$counts['pending']} to anonymize, {$counts['kept']} kept. Nothing was changed: run it again with --force.");

            return 0;
        }

        $out->line("{$counts['anonymized']} anonymized, {$counts['kept']} kept.");

        return 0;
    }
}
