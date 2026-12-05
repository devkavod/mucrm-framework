<?php

namespace MUCRM\engine\database\migrations;

abstract class migration
{
    /**
     * DDL não usa transação por padrão (MySQL faz commit implícito).
     */
    public bool $withinTransaction = false;

    abstract public function up(): void;

    abstract public function down(): void;
}
