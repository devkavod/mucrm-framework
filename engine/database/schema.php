<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\model;

/**
 * Base class for application models.
 *
 *   class post extends schema
 *   {
 *       protected string $table      = 'posts';
 *       protected string $primaryKey = 'id';      // default: 'id'
 *       protected bool   $timestamps = false;     // default: true (created_at/updated_at)
 *
 *       protected $fillable = ['title', 'content', 'active'];
 *       protected $casts    = ['active' => 'boolean'];
 *       protected $hidden   = ['password'];
 *   }
 *
 * Declare the properties with exactly these types: $table, $primaryKey, and
 * $timestamps are typed on the base model; $fillable, $casts, and $hidden are not.
 * Repeating a type that differs from the base model causes a PHP fatal error.
 */
abstract class schema extends model
{
}
