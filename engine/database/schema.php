<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\model;

/**
 * Schema base V4 — convenção de domínio sobre o Eloquent legado.
 *
 * Cada Domain deve declarar:
 *   protected string $table = 'nome_tabela';
 *   protected string $primaryKey = 'id';
 *   protected array $fillable = [...];
 *   protected array $guarded = [...];
 */
abstract class schema extends model
{
}
