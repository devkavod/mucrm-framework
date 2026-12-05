<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\model;

/**
 * Classe base dos models da aplicação.
 *
 *   class post extends schema
 *   {
 *       protected string $table      = 'posts';
 *       protected string $primaryKey = 'id';      // padrão: 'id'
 *       protected bool   $timestamps = false;     // padrão: true (created_at/updated_at)
 *
 *       protected $fillable = ['title', 'content', 'active'];
 *       protected $casts    = ['active' => 'boolean'];
 *       protected $hidden   = ['password'];
 *   }
 *
 * Declare as propriedades exatamente com os tipos acima: $table, $primaryKey e
 * $timestamps são tipadas no model base; $fillable, $casts e $hidden não são.
 * Repetir o tipo diferente do model base gera erro fatal do PHP.
 */
abstract class schema extends model
{
}
