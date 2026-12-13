<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\builder;

/**
 * Retenção: o model diz o que já passou do prazo e o php mucrm model:prune apaga.
 *
 *   class access_log extends model
 *   {
 *       use prunable;
 *
 *       // Logs de acesso ficam 180 dias.
 *       public function prunable(): builder
 *       {
 *           return static::query()->where('created_at', '<', date('Y-m-d', strtotime('-180 days')));
 *       }
 *
 *       // Opcional: roda antes de apagar cada registro (apagar o arquivo, avisar).
 *       protected function pruning(): void
 *       {
 *       }
 *   }
 *
 * Cada registro é apagado pelo delete() do model: os eventos rodam (a auditoria
 * registra) e, com soft_deletes, a linha sai de verdade (force_delete), inclusive
 * as que já estavam na lixeira.
 *
 * O model:prune entra sozinho no cron:run (config system.prune.schedule, padrão 03:00)
 * quando o app tem algum model com esta trait.
 */
trait prunable
{
    /** A consulta dos registros que já podem ser apagados. */
    abstract public function prunable(): builder;

    /**
     * Apaga, em lotes, tudo o que prunable() devolve. Devolve quantos saíram.
     */
    public static function prune_all(int $chunk = 1000): int
    {
        $chunk = max(1, $chunk);
        $total = 0;

        while (true) {
            $records = static::prunable_query()->limit($chunk)->get();

            if (count($records) === 0) {
                break;
            }

            $deleted = 0;

            foreach ($records as $record) {
                $record->pruning();

                $removed = method_exists($record, 'force_delete')
                    ? $record->force_delete()
                    : $record->delete();

                if ($removed) {
                    $deleted++;
                }
            }

            $total += $deleted;

            // Um listener que cancela o delete devolveria os mesmos registros para
            // sempre: sem nada apagado no lote, para.
            if ($deleted === 0 || count($records) < $chunk) {
                break;
            }
        }

        return $total;
    }

    /** Quantos registros o prune apagaria agora (model:prune --pretend). */
    public static function prunable_count(): int
    {
        return static::prunable_query()->count();
    }

    /** Chamado antes de apagar cada registro. */
    protected function pruning(): void
    {
    }

    /** prunable() com a lixeira junto, quando o model usa soft_deletes. */
    private static function prunable_query(): builder
    {
        $instance = new static();
        $query    = $instance->prunable();

        if (method_exists($instance, 'force_delete')) {
            $query = $query->with_deleted();
        }

        return $query;
    }
}
