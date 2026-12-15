<?php

namespace MUCRM\engine\support\validation;

use MUCRM\engine\eloquent\container;
use MUCRM\engine\support\log;

/**
 * Basic validator rules: type, size, list, and database.
 * Each rule receives (value, parameters, field path) and returns true when it passes.
 */
trait basic_rules
{
    /** Field is present and not empty. */
    private function rule_required(mixed $value, array $params, string $path): bool
    {
        return !self::is_empty($value);
    }

    private function rule_numeric(mixed $value, array $params, string $path): bool
    {
        return is_numeric($value);
    }

    private function rule_integer(mixed $value, array $params, string $path): bool
    {
        return !is_bool($value) && filter_var($value, FILTER_VALIDATE_INT) !== false;
    }

    private function rule_float(mixed $value, array $params, string $path): bool
    {
        return !is_bool($value) && filter_var($value, FILTER_VALIDATE_FLOAT) !== false;
    }

    private function rule_array(mixed $value, array $params, string $path): bool
    {
        return is_array($value);
    }

    private function rule_boolean(mixed $value, array $params, string $path): bool
    {
        return in_array($value, [true, false, 1, 0, 'true', 'false', '1', '0'], true);
    }

    private function rule_string(mixed $value, array $params, string $path): bool
    {
        return is_string($value);
    }

    private function rule_email(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function rule_url(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /** Letters only (no accents, spaces, or symbols). */
    private function rule_alpha(mixed $value, array $params, string $path): bool
    {
        return is_scalar($value) && ctype_alpha((string) $value);
    }

    /** Letters and numbers only. */
    private function rule_alphanumeric(mixed $value, array $params, string $path): bool
    {
        return is_scalar($value) && ctype_alnum((string) $value);
    }

    /** At least N characters (min:8). */
    private function rule_min(mixed $value, array $params, string $path): bool
    {
        if (!is_scalar($value) || $value === '') {
            return false;
        }

        return mb_strlen((string) $value) >= (int) ($params[0] ?? 0);
    }

    /** At most N characters (max:120). */
    private function rule_max(mixed $value, array $params, string $path): bool
    {
        if ($value !== null && !is_scalar($value)) {
            return false;
        }

        return mb_strlen((string) ($value ?? '')) <= (int) ($params[0] ?? 0);
    }

    /** Number between min and max (between:1,10). */
    private function rule_between(mixed $value, array $params, string $path): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        return $value >= (int) ($params[0] ?? 0) && $value <= (int) ($params[1] ?? 0);
    }

    /** Number whose digit count is between min and max (digits_between:4,6). */
    private function rule_digits_between(mixed $value, array $params, string $path): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        $length = strlen((string) $value);

        return $length >= (int) ($params[0] ?? 0) && $length <= (int) ($params[1] ?? 0);
    }

    /** Value is in a list (in:pf,pj). Compared as text: true does not pass for 'pf'. */
    private function rule_in(mixed $value, array $params, string $path): bool
    {
        if (!is_scalar($value)) {
            return false;
        }

        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }

        return in_array((string) $value, $params, true);
    }

    /** Equal (===) to another field (match:password_confirm). */
    private function rule_match(mixed $value, array $params, string $path): bool
    {
        return $value === $this->lookup($params[0] ?? '')[1];
    }

    /** A date strtotime understands (2026-03-04, 'today'). For d/m/Y use date_format. */
    private function rule_date(mixed $value, array $params, string $path): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return true;
        }

        return is_string($value) && trim($value) !== '' && strtotime($value) !== false;
    }

    /**
     * A row exists in the database: exists:table,column[,extra_column,extra_value].
     * Empty passes (let required reject it).
     */
    private function rule_exists(mixed $value, array $params, string $path): bool
    {
        if (empty($value)) {
            return true;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $table       = preg_replace('/[^a-zA-Z0-9_]/', '', $params[0] ?? '');
        $column      = preg_replace('/[^a-zA-Z0-9_]/', '', $params[1] ?? '');
        $extraColumn = isset($params[2]) ? preg_replace('/[^a-zA-Z0-9_]/', '', $params[2]) : null;
        $extraValue  = $params[3] ?? null;

        // 'true'/'false' become 1/0 (TINYINT/BIT columns).
        if ($extraValue !== null) {
            $lower = strtolower($extraValue);

            if ($lower === 'true') {
                $extraValue = 1;
            } elseif ($lower === 'false') {
                $extraValue = 0;
            }
        }

        try {
            if ($extraColumn && $extraValue !== null) {
                return self::database_has_row("SELECT 1 FROM {$table} WHERE {$column} = ? AND {$extraColumn} = ?", [$value, $extraValue]);
            }

            return self::database_has_row("SELECT 1 FROM {$table} WHERE {$column} = ?", [$value]);
        } catch (\Throwable $e) {
            log::error('Validator@exists falhou', [
                'table'   => $table,
                'column'  => $column,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Value is not already used: unique:table,column[,ignored_id,id_column[,column,value...]].
     * The ignored id is for edits (the row itself does not count).
     */
    private function rule_unique(mixed $value, array $params, string $path): bool
    {
        if (empty($value)) {
            return true;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $table        = preg_replace('/[^a-zA-Z0-9_]/', '', $params[0] ?? '');
        $column       = preg_replace('/[^a-zA-Z0-9_]/', '', $params[1] ?? '');
        $ignoreValue  = $params[2] ?? null;
        $ignoreColumn = preg_replace('/[^a-zA-Z0-9_]/', '', $params[3] ?? 'id');

        $sql   = "SELECT 1 FROM {$table} WHERE {$column} = ?";
        $binds = [$value];

        // Empty = create: ignore nothing.
        if ($ignoreValue !== null && $ignoreValue !== '' && $ignoreValue !== 'null') {
            $sql .= " AND {$ignoreColumn} != ?";
            $binds[] = $ignoreValue;
        }

        // 'column', 'value' pairs starting at index 4.
        for ($i = 4; $i < count($params); $i += 2) {
            if (isset($params[$i], $params[$i + 1])) {
                $extraCol = preg_replace('/[^a-zA-Z0-9_]/', '', $params[$i]);

                $sql .= " AND {$extraCol} = ?";
                $binds[] = $params[$i + 1];
            }
        }

        try {
            return !self::database_has_row($sql, $binds);
        } catch (\Throwable $e) {
            log::error('Validator@unique falhou', [
                'table'   => $table,
                'column'  => $column,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Did the query return a row? Uses the container's default connection (the same one as DB::).
     *
     * @param list<mixed> $binds
     */
    private static function database_has_row(string $sql, array $binds): bool
    {
        $pdo = container::get('db');

        if ($pdo === null) {
            throw new \RuntimeException('Nenhuma conexão de banco registrada para as regras exists/unique.');
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($binds);
        $row = $stmt->fetch();
        $stmt->closeCursor();

        return $row !== false;
    }
}
