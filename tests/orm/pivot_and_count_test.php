<?php

namespace MUCRM\Tests\orm;

use MUCRM\Tests\orm\models\{orm_account, orm_post, orm_role, orm_user};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Operações de pivô (belongs_to_many) e with_count() para todos os tipos de relação.
 */
class pivot_and_count_test extends orm_case
{
    private function role_ids(int $user_id): array
    {
        $rows = $this->pdo->query("SELECT role_id FROM role_user WHERE user_id = {$user_id} ORDER BY role_id")->fetchAll(\PDO::FETCH_COLUMN);

        return array_map('intval', $rows);
    }

    #[DataProvider('drivers')]
    public function test_attach_and_detach(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 3)->get()->first();

        $user->roles()->attach([1, 2], ['level' => 9]);
        $this->assertSame([1, 2], $this->role_ids(3));
        $this->assertSame('9', (string) $this->pdo->query('SELECT level FROM role_user WHERE user_id = 3 AND role_id = 1')->fetchColumn());

        $user->roles()->detach(1);
        $this->assertSame([2], $this->role_ids(3));

        $user->roles()->detach();
        $this->assertSame([], $this->role_ids(3));
        $this->assertSame([1, 3], $this->role_ids(1), 'detach() sem IDs só remove os vínculos deste usuário.');
    }

    #[DataProvider('drivers')]
    public function test_sync(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        // Antes: array_map() na collection lançava TypeError.
        $result = $user->roles()->sync([3, 2]);

        $this->assertSame([2], array_map('intval', $result['attached']));
        $this->assertSame([1], array_map('intval', $result['detached']));
        $this->assertSame([2, 3], $this->role_ids(1));
    }

    #[DataProvider('drivers')]
    public function test_toggle(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $result = $user->roles()->toggle([1, 2]);

        $this->assertSame([2], array_map('intval', $result['attached']));
        $this->assertSame([1], array_map('intval', $result['detached']));
        $this->assertSame([2, 3], $this->role_ids(1));
    }

    #[DataProvider('drivers')]
    public function test_with_count_for_every_relation_type(string $driver): void
    {
        $this->boot($driver);

        $queries = $this->count_queries(function () use (&$users) {
            $users = orm_user::query()->with_count(['posts', 'roles', 'profile'])->order_by('id')->get()->get_items();
        });

        $this->assertSame(4, $queries, 'users + 1 contagem por relação.');
        $this->assertSame([2, 1, 0], array_map(fn ($u) => (int) $u->posts_count, $users));
        // belongs_to_many conta na pivô (antes contava a tabela errada).
        $this->assertSame([2, 1, 0], array_map(fn ($u) => (int) $u->roles_count, $users));
        $this->assertSame([1, 1, 0], array_map(fn ($u) => (int) $u->profile_count, $users));

        $posts = orm_post::query()->with_count('comments', 'user')->order_by('id')->get()->get_items();
        $this->assertSame([2, 0, 1], array_map(fn ($p) => (int) $p->comments_count, $posts));

        $roles = orm_role::query()->with_count('users')->order_by('id')->get()->get_items();
        $this->assertSame([1, 1, 1], array_map(fn ($r) => (int) $r->users_count, $roles));
    }

    #[DataProvider('drivers')]
    public function test_with_count_respects_database_comparison_semantics(string $driver): void
    {
        $this->boot($driver);

        $accounts = orm_account::query()->with_count(['contacts', 'contacts_binary', 'contacts_padded'])->order_by('account_code')->get()->get_items();
        $counts   = [];

        foreach ($accounts as $account) {
            $counts[$account->account_code] = [(int) $account->contacts_count, (int) $account->contacts_binary_count, (int) $account->contacts_padded_count];
        }

        $this->assertSame(['admin' => [2, 1, 1], 'guest' => [0, 0, 0], 'partner' => [1, 1, 1]], $counts);
    }

    #[DataProvider('drivers')]
    public function test_with_count_and_with_together_and_pagination(string $driver): void
    {
        $this->boot($driver);

        $page = orm_user::query()->with('posts')->with_count('posts')->order_by('id')->paginate(2, 1);
        $items = iterator_to_array($page);

        $this->assertCount(2, $items);
        $this->assertSame([2, 1], array_map(fn ($u) => (int) $u->posts_count, $items));
        $this->assertSame([2, 1], array_map(fn ($u) => count($u->posts), $items));
    }
}
