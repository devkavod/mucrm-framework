<?php

namespace MUCRM\Tests\query_builder;

use DateTimeImmutable;
use InvalidArgumentException;
use MUCRM\engine\eloquent\builder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Compilação SQL + bindings de cada where, nos drivers MySQL e SQL Server
 * (e PostgreSQL onde a sintaxe difere).
 */
class wheres_compile_test extends query_builder_case
{
    // ─── Wheres básicos ──────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_where_basic_and_operator(string $driver): void
    {
        $query = $this->query($driver)->where('Name', 'MariaLima')->where('Credit', '>=', 400);

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'Name') . ' = ? AND ' . $this->q($driver, 'Credit') . ' >= ?'),
            $query->to_sql()
        );
        $this->assertSame(['MariaLima', 400], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_qualified_column(string $driver): void
    {
        $query = $this->query($driver)->where('Customer.Name', 'MariaLima');

        $this->assertSame($this->select_where($driver, $this->q($driver, 'Customer.Name') . ' = ?'), $query->to_sql());
    }

    #[DataProvider('drivers')]
    public function test_where_array_adds_and_conditions(string $driver): void
    {
        $query = $this->query($driver)->where(['Segment' => 16, 'Flags' => 0]);

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'Segment') . ' = ? AND ' . $this->q($driver, 'Flags') . ' = ?'),
            $query->to_sql()
        );
        $this->assertSame([16, 0], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_null_value_is_bound_not_converted(string $driver): void
    {
        // Segurança: variável nula NÃO vira IS NULL implicitamente (use where_null()).
        $query = $this->query($driver)->where('Company', null)->where('Credit', '>', null);

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'Company') . ' = ? AND ' . $this->q($driver, 'Credit') . ' > ?'),
            $query->to_sql()
        );
        $this->assertSame([null, null], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_in_operator_delegates_to_where_in(string $driver): void
    {
        $query = $this->query($driver)->where('Segment', 'IN', [0, 16])->where('Segment', 'not in', [32]);

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'Segment') . ' IN (?, ?) AND ' . $this->q($driver, 'Segment') . ' NOT IN (?)'),
            $query->to_sql()
        );
        $this->assertSame([0, 16, 32], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_or_where_with_two_arguments(string $driver): void
    {
        $query = $this->query($driver)->where('Name', 'A')->or_where('Name', 'B');

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'Name') . ' = ? OR ' . $this->q($driver, 'Name') . ' = ?'),
            $query->to_sql()
        );
        $this->assertSame(['A', 'B'], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_normalizes_values(string $driver): void
    {
        $query = $this->query($driver)
            ->where('Active', true)
            ->where('Blocked', false)
            ->where('created_at', '>', new DateTimeImmutable('2025-03-04 10:11:12'));

        // Com o T o DATETIME do SQL Server lê ano-mês-dia em qualquer idioma do login.
        $date = $driver === 'sqlsrv' ? '2025-03-04T10:11:12' : '2025-03-04 10:11:12';

        $this->assertSame([1, 0, $date], $query->get_bindings());
    }

    public function test_where_rejects_invalid_operator(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where('Name', '; DROP TABLE x', 'a');
    }

    public function test_where_rejects_array_value(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where('Name', '=', ['a', 'b']);
    }

    public function test_where_rejects_empty_or_aliased_column(): void
    {
        foreach (['', '   ', '*', 'Name as n'] as $column) {
            try {
                $this->query('mysql')->where($column, 1);
                $this->fail("Coluna aceita indevidamente: '{$column}'");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[DataProvider('drivers')]
    public function test_identifier_injection_is_neutralized(string $driver): void
    {
        $sql = $this->query($driver)->where('Name`]; DROP TABLE Customer; --', 1)->to_sql();

        $this->assertStringNotContainsString(';', $sql);
        $this->assertStringNotContainsString('--', $sql);
        $this->assertSame($this->select_where($driver, $this->q($driver, 'NameDROPTABLECustomer') . ' = ?'), $sql);
    }

    #[DataProvider('drivers')]
    public function test_where_column(string $driver): void
    {
        $query = $this->query($driver)
            ->where_column('Customer.Name', 'CompanyMember.Name')
            ->where_column('Credit', '>', 'MinLevel')
            ->or_where_column('A', 'B');

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'Customer.Name') . ' = ' . $this->q($driver, 'CompanyMember.Name')
                . ' AND ' . $this->q($driver, 'Credit') . ' > ' . $this->q($driver, 'MinLevel')
                . ' OR ' . $this->q($driver, 'A') . ' = ' . $this->q($driver, 'B')
            ),
            $query->to_sql()
        );
        $this->assertSame([], $query->get_bindings());
    }

    public function test_where_column_legacy_boolean_signature(): void
    {
        $query = $this->query('mysql')->where('X', 1)->where_column('A', 'B', 'OR');

        $this->assertSame($this->select_where('mysql', '`X` = ? OR `A` = `B`'), $query->to_sql());
    }

    // ─── Listas e valores ────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_where_in_and_not_in(string $driver): void
    {
        $query = $this->query($driver)
            ->where_in('Segment', [0, 1, null, '', 16])
            ->where_not_in('Name', ['GM', 'ADM']);

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'Segment') . ' IN (?, ?, ?) AND ' . $this->q($driver, 'Name') . ' NOT IN (?, ?)'),
            $query->to_sql()
        );
        $this->assertSame([0, 1, 16, 'GM', 'ADM'], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_in_empty_arrays(string $driver): void
    {
        $query = $this->query($driver)->where_in('Segment', [])->or_where_not_in('Segment', [null, '']);

        $this->assertSame($this->select_where($driver, '1 = 0 OR 1 = 1'), $query->to_sql());
        $this->assertSame([], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_or_where_in_variants(string $driver): void
    {
        $query = $this->query($driver)->where('A', 1)->or_where_in('B', [2])->or_where_not_in('C', [3]);

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'A') . ' = ? OR ' . $this->q($driver, 'B') . ' IN (?) OR ' . $this->q($driver, 'C') . ' NOT IN (?)'),
            $query->to_sql()
        );
        $this->assertSame([1, 2, 3], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_null_variants(string $driver): void
    {
        $query = $this->query($driver)->where_null('A')->where_not_null('B')->or_where_null('C')->or_where_not_null('D');

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'A') . ' IS NULL AND ' . $this->q($driver, 'B') . ' IS NOT NULL OR '
                . $this->q($driver, 'C') . ' IS NULL OR ' . $this->q($driver, 'D') . ' IS NOT NULL'
            ),
            $query->to_sql()
        );
    }

    #[DataProvider('drivers')]
    public function test_where_between_and_not_between(string $driver): void
    {
        $query = $this->query($driver)
            ->where_between('Credit', [100, 400])
            ->where_not_between('ResetCount', ['min' => 1, 'max' => 5])
            ->or_where_between('Money', [0, 10]);

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'Credit') . ' BETWEEN ? AND ? AND ' . $this->q($driver, 'ResetCount') . ' NOT BETWEEN ? AND ? OR '
                . $this->q($driver, 'Money') . ' BETWEEN ? AND ?'
            ),
            $query->to_sql()
        );
        $this->assertSame([100, 400, 1, 5, 0, 10], $query->get_bindings());
    }

    public function test_where_between_requires_exactly_two_values(): void
    {
        foreach ([[1], [1, 2, 3], [null, 2]] as $values) {
            try {
                $this->query('mysql')->where_between('Credit', $values);
                $this->fail('where_between aceitou valores inválidos.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ─── Datas ───────────────────────────────────────────────────────────────

    public function test_where_date_per_driver(): void
    {
        $this->assertSame(
            $this->select_where('mysql', 'DATE(`created_at`) >= ?'),
            $this->query('mysql')->where_date('created_at', '>=', '2024-01-15 13:00')->to_sql()
        );
        $this->assertSame(
            $this->select_where('sqlsrv', 'CAST([created_at] AS DATE) = ?'),
            $this->query('sqlsrv')->where_date('created_at', new DateTimeImmutable('2024-01-15 23:59'))->to_sql()
        );
        $this->assertSame(['2024-01-15'], $this->query('sqlsrv')->where_date('created_at', '2024-01-15 23:59:59')->get_bindings());
    }

    public function test_where_date_rejects_invalid_values(): void
    {
        foreach (['', 'não é data', null, ['2024-01-01']] as $value) {
            try {
                $this->query('mysql')->where_date('created_at', $value);
                $this->fail('where_date aceitou valor inválido.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_where_date_rejects_like_operator(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where_date('created_at', 'LIKE', '2024-01-01');
    }

    public function test_where_date_parts_per_driver(): void
    {
        $mysql = $this->query('mysql')->where_day('d', 5)->where_month('d', '>=', '3')->or_where_year('d', 2025);
        $this->assertSame($this->select_where('mysql', 'DAY(`d`) = ? AND MONTH(`d`) >= ? OR YEAR(`d`) = ?'), $mysql->to_sql());
        $this->assertSame([5, 3, 2025], $mysql->get_bindings());

        $sqlsrv = $this->query('sqlsrv')->where_day('d', 5)->where_month('d', 3)->where_year('d', '<', 2025);
        $this->assertSame(
            $this->select_where('sqlsrv', 'DATEPART(day, [d]) = ? AND DATEPART(month, [d]) = ? AND DATEPART(year, [d]) < ?'),
            $sqlsrv->to_sql()
        );

        $pgsql = $this->query('pgsql')->where_month('d', 12);
        $this->assertSame('SELECT * FROM "Customer" WHERE EXTRACT(MONTH FROM "d") = ?', $pgsql->to_sql());
    }

    public function test_where_date_parts_accept_datetime(): void
    {
        $date  = new DateTimeImmutable('2025-07-09');
        $query = $this->query('mysql')->where_day('d', $date)->where_month('d', $date)->where_year('d', $date);

        $this->assertSame([9, 7, 2025], $query->get_bindings());
    }

    public function test_where_date_parts_validate_range(): void
    {
        $cases = [['where_month', 13], ['where_month', 0], ['where_day', 32], ['where_year', 0], ['where_month', 'março'], ['where_day', null]];

        foreach ($cases as [$method, $value]) {
            try {
                $this->query('mysql')->{$method}('d', $value);
                $this->fail("{$method} aceitou valor inválido.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ─── Avançados ───────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_where_raw_keeps_binding_position(string $driver): void
    {
        $query = $this->query($driver)->where('A', 1)->where_raw('Credit + ? > ?', [10, 400])->where('B', 2);

        $this->assertSame([1, 10, 400, 2], $query->get_bindings());
        $this->assertStringContainsString('AND Credit + ? > ? AND', $query->to_sql());
    }

    #[DataProvider('drivers')]
    public function test_where_nested_groups_conditions(string $driver): void
    {
        $query = $this->query($driver)
            ->where('Flags', 0)
            ->where_nested(function (builder $q) {
                $q->where('Segment', 16)->or_where('Segment', 17);
            })
            ->or_where(function (builder $q) {
                $q->where('Name', 'GM')->where_null('Company');
            });

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'Flags') . ' = ? AND (' . $this->q($driver, 'Segment') . ' = ? OR ' . $this->q($driver, 'Segment') . ' = ?)'
                . ' OR (' . $this->q($driver, 'Name') . ' = ? AND ' . $this->q($driver, 'Company') . ' IS NULL)'
            ),
            $query->to_sql()
        );
        $this->assertSame([0, 16, 17, 'GM'], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_deeply_nested_groups(string $driver): void
    {
        $query = $this->query($driver)->where_nested(function (builder $q) {
            $q->where('A', 1)->or_where_nested(function (builder $q) {
                $q->where('B', 2)->where_nested(function (builder $q) {
                    $q->where('C', 3)->or_where('D', 4);
                });
            });
        });

        $this->assertSame(
            $this->select_where(
                $driver,
                '(' . $this->q($driver, 'A') . ' = ? OR (' . $this->q($driver, 'B') . ' = ? AND ('
                . $this->q($driver, 'C') . ' = ? OR ' . $this->q($driver, 'D') . ' = ?)))'
            ),
            $query->to_sql()
        );
        $this->assertSame([1, 2, 3, 4], $query->get_bindings());
    }

    public function test_empty_nested_group_is_ignored(): void
    {
        $query = $this->query('mysql')->where('A', 1)->where_nested(function () {
        });

        $this->assertSame($this->select_where('mysql', '`A` = ?'), $query->to_sql());
    }

    #[DataProvider('drivers')]
    public function test_where_exists_with_closure_keeps_binding_order(string $driver): void
    {
        $query = $this->query($driver)
            ->where('Flags', 0)
            ->where_exists(function (builder $q) {
                $q->table('CompanyMember')->where_column('CompanyMember.Name', 'Customer.Name')->where('Status', 128);
            })
            ->where('Credit', '>', 300);

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'Flags') . ' = ? AND EXISTS (SELECT * FROM ' . $this->q($driver, 'CompanyMember') . ' WHERE '
                . $this->q($driver, 'CompanyMember.Name') . ' = ' . $this->q($driver, 'Customer.Name') . ' AND '
                . $this->q($driver, 'Status') . ' = ?) AND ' . $this->q($driver, 'Credit') . ' > ?'
            ),
            $query->to_sql()
        );
        $this->assertSame([0, 128, 300], $query->get_bindings());
        $this->assertSame([0, 128, 300], $query->get_final_bindings());
        $this->assertSame([0, 128, 300], $query->get_where_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_not_exists_with_builder(string $driver): void
    {
        $sub   = $this->query($driver, 'CompanyMember')->where_column('CompanyMember.Name', 'Customer.Name');
        $query = $this->query($driver)->where_not_exists($sub)->or_where_exists($this->query($driver, 'Company')->where('Owner', 'X'));

        $this->assertSame(
            $this->select_where(
                $driver,
                'NOT EXISTS (SELECT * FROM ' . $this->q($driver, 'CompanyMember') . ' WHERE ' . $this->q($driver, 'CompanyMember.Name') . ' = '
                . $this->q($driver, 'Customer.Name') . ') OR EXISTS (SELECT * FROM ' . $this->q($driver, 'Company') . ' WHERE '
                . $this->q($driver, 'Owner') . ' = ?)'
            ),
            $query->to_sql()
        );
        $this->assertSame(['X'], $query->get_bindings());
    }

    public function test_where_exists_requires_table(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where_exists(function (builder $q) {
            $q->where('A', 1);
        });
    }

    #[DataProvider('drivers')]
    public function test_exists_inside_nested_group(string $driver): void
    {
        $query = $this->query($driver)->where('A', 1)->or_where(function (builder $q) {
            $q->where('B', 2)->where_exists(fn (builder $s) => $s->table('Company')->where('Score', '>', 3));
        });

        $this->assertStringContainsString(
            '(' . $this->q($driver, 'B') . ' = ? AND EXISTS (SELECT * FROM ' . $this->q($driver, 'Company') . ' WHERE ' . $this->q($driver, 'Score') . ' > ?))',
            $query->to_sql()
        );
        $this->assertSame([1, 2, 3], $query->get_final_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_sub_with_select_bindings(string $driver): void
    {
        $query = $this->query($driver)
            ->where('A', 1)
            ->where_sub('Credit', '>', function (builder $q) {
                $q->table('Customer')->select_raw('AVG(Credit) + ?', [5])->where('Segment', 16);
            })
            ->or_where_sub('Name', 'IN', $this->query($driver, 'CompanyMember')->select('Name')->where('TradeName', 'MUCRM'))
            ->where('B', 2);

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'A') . ' = ? AND ' . $this->q($driver, 'Credit') . ' > (SELECT AVG(Credit) + ? FROM '
                . $this->q($driver, 'Customer') . ' WHERE ' . $this->q($driver, 'Segment') . ' = ?) OR ' . $this->q($driver, 'Name')
                . ' IN (SELECT ' . $this->q($driver, 'Name') . ' FROM ' . $this->q($driver, 'CompanyMember') . ' WHERE '
                . $this->q($driver, 'TradeName') . ' = ?) AND ' . $this->q($driver, 'B') . ' = ?'
            ),
            $query->to_sql()
        );
        $this->assertSame([1, 5, 16, 'MUCRM', 2], $query->get_final_bindings());
    }

    public function test_where_sub_rejects_like(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where_sub('Name', 'LIKE', $this->query('mysql', 'X'));
    }

    // ─── Pesquisa ────────────────────────────────────────────────────────────

    public function test_where_like_per_driver(): void
    {
        $mysql = $this->query('mysql')->where_like('Name', 'Maria%')->where_not_like('Name', '%GM%')->or_where_like('Name', 'A%', true);
        $this->assertSame(
            $this->select_where('mysql', '`Name` LIKE ? AND `Name` NOT LIKE ? OR CAST(`Name` AS BINARY) LIKE CAST(? AS BINARY)'),
            $mysql->to_sql()
        );
        $this->assertSame(['Maria%', '%GM%', 'A%'], $mysql->get_bindings());

        $sqlsrv = $this->query('sqlsrv')->where_like('Name', 'Maria%')->where_not_like('Name', 'X%', 'AND', true);
        $this->assertSame(
            $this->select_where('sqlsrv', '[Name] LIKE ? AND [Name] COLLATE Latin1_General_CS_AS NOT LIKE ?'),
            $sqlsrv->to_sql()
        );

        $pgsql = $this->query('pgsql')->where_like('Name', 'maria%')->or_where_not_like('Name', 'X%', true);
        $this->assertSame('SELECT * FROM "Customer" WHERE "Name" ILIKE ? OR "Name" NOT LIKE ?', $pgsql->to_sql());
    }

    public function test_where_like_rejects_null(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where_like('Name', null);
    }

    // ─── Múltiplas colunas ───────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_where_any_all_none(string $driver): void
    {
        $query = $this->query($driver)
            ->where('Flags', 0)
            ->where_any(['Name', 'AccountID'], 'LIKE', '%maria%')
            ->where_all(['Strength', 'Dexterity'], '>=', 100)
            ->where_none(['Name', 'AccountID'], 'admin');

        $name = $this->q($driver, 'Name');
        $acc  = $this->q($driver, 'AccountID');

        $this->assertSame(
            $this->select_where(
                $driver,
                $this->q($driver, 'Flags') . " = ? AND ({$name} LIKE ? OR {$acc} LIKE ?) AND ("
                . $this->q($driver, 'Strength') . ' >= ? AND ' . $this->q($driver, 'Dexterity') . " >= ?) AND NOT ({$name} = ? OR {$acc} = ?)"
            ),
            $query->to_sql()
        );
        $this->assertSame([0, '%maria%', '%maria%', 100, 100, 'admin', 'admin'], $query->get_bindings());
    }

    #[DataProvider('drivers')]
    public function test_where_any_or_variant_with_two_arguments(string $driver): void
    {
        $query = $this->query($driver)->where('A', 1)->or_where_any(['B', 'C'], 'x');

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'A') . ' = ? OR (' . $this->q($driver, 'B') . ' = ? OR ' . $this->q($driver, 'C') . ' = ?)'),
            $query->to_sql()
        );
        $this->assertSame([1, 'x', 'x'], $query->get_bindings());
    }

    public function test_where_any_requires_columns(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('mysql')->where_any([], '=', 1);
    }

    // ─── Combinações e drivers ───────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_and_or_precedence_is_preserved_as_written(string $driver): void
    {
        // Sem agrupamento o SQL segue a precedência padrão (AND antes de OR);
        // o builder não reordena nada.
        $sql = $this->query($driver)->where('A', 1)->or_where('B', 2)->where('C', 3)->to_sql();

        $this->assertSame(
            $this->select_where($driver, $this->q($driver, 'A') . ' = ? OR ' . $this->q($driver, 'B') . ' = ? AND ' . $this->q($driver, 'C') . ' = ?'),
            $sql
        );
    }

    public function test_sql_server_top_and_pagination_with_wheres(): void
    {
        $top = $this->query('sqlsrv')->where_in('Segment', [1, 2])->limit(5);
        $this->assertSame('SELECT TOP 5 * FROM [Customer] WHERE [Segment] IN (?, ?)', $top->to_sql());

        $paged = $this->query('sqlsrv')->select('Name')->where_like('Name', 'A%')->order_by('Name')->limit(10)->offset(20);
        $this->assertSame(
            'SELECT [Name] FROM (SELECT [Name], ROW_NUMBER() OVER (ORDER BY [Name] ASC) AS [__row_num__] FROM [Customer] WHERE [Name] LIKE ?)'
            . ' AS [__paged__] WHERE [__row_num__] BETWEEN 21 AND 30 ORDER BY [__row_num__] ASC',
            $paged->to_sql()
        );
    }

    public function test_mysql_limit_offset_with_wheres(): void
    {
        $sql = $this->query('mysql')->where_not_null('Company')->limit(10)->offset(20)->to_sql();

        $this->assertSame('SELECT * FROM `Customer` WHERE `Company` IS NOT NULL LIMIT 10 OFFSET 20', $sql);
    }
}
