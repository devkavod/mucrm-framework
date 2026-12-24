<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\Tests\orm\models\{orm_account, orm_contact, orm_comment, orm_post, orm_profile, orm_role, orm_user};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Eager loading com with(): tipos de retorno, uma consulta por relação,
 * caminhos aninhados, closures e pareamento feito pelo banco.
 */
class eager_loading_test extends orm_case
{
    #[DataProvider('drivers')]
    public function test_each_relation_type_returns_the_standard_type(string $driver): void
    {
        $this->boot($driver);

        $users = orm_user::query()->with('posts', 'profile', 'roles')->order_by('id')->get()->get_items();

        // has_many / belongs_to_many → Collection (antes: array PHP no eager)
        $this->assertInstanceOf(collection::class, $users[0]->posts);
        $this->assertInstanceOf(collection::class, $users[0]->roles);
        $this->assertInstanceOf(collection::class, $users[2]->posts);
        $this->assertCount(0, $users[2]->posts);

        // has_one → model | null
        $this->assertInstanceOf(orm_profile::class, $users[0]->profile);
        $this->assertNull($users[2]->profile);

        $this->assertSame([['A1', 'A2'], ['B1'], []], array_map(fn ($u) => $this->names($u->posts, 'title'), $users));
        $this->assertSame([['admin', 'vip'], ['mod'], []], array_map(fn ($u) => $this->names($u->roles), $users));

        $posts = orm_post::query()->with('user')->order_by('id')->get()->get_items();
        $this->assertSame(['Ana', 'Ana', 'Bia'], array_map(fn ($p) => $p->user->name, $posts));
    }

    #[DataProvider('drivers')]
    public function test_eager_matches_lazy_results(string $driver): void
    {
        $this->boot($driver);

        $eager = orm_user::query()->with('posts', 'roles')->order_by('id')->get()->get_items();

        foreach ([1, 2, 3] as $index => $id) {
            $lazy = orm_user::query()->where('id', $id)->get()->first();

            $this->assertSame($this->names($lazy->posts, 'title'), $this->names($eager[$index]->posts, 'title'));
            $this->assertSame($this->names($lazy->roles), $this->names($eager[$index]->roles));
        }
    }

    #[DataProvider('drivers')]
    public function test_one_query_per_relation_without_n_plus_one(string $driver): void
    {
        $this->boot($driver);

        $queries = $this->count_queries(function () {
            $users = orm_user::query()->with('posts', 'profile')->get();

            foreach ($users as $user) {
                count($user->posts);
                $user->profile;
            }
        });

        $this->assertSame(3, $queries, 'users + posts + profiles.');
    }

    #[DataProvider('drivers')]
    public function test_same_base_relation_is_queried_once(string $driver): void
    {
        $this->boot($driver);

        $queries = $this->count_queries(function () use (&$users) {
            $users = orm_user::query()->with('posts', 'posts.comments', 'posts.user')->order_by('id')->get()->get_items();
        });

        // users + posts (uma vez) + comments + users dos posts
        $this->assertSame(4, $queries);

        $first = $users[0]->posts->first();
        $this->assertTrue($first->relation_loaded('comments'), 'posts.comments não pode ser apagado por posts.user.');
        $this->assertTrue($first->relation_loaded('user'));
        $this->assertSame(['c1', 'c2'], $this->names($first->comments, 'body'));
        $this->assertSame('Ana', $first->user->name);
    }

    #[DataProvider('drivers')]
    public function test_nested_closure_is_applied_on_the_last_level(string $driver): void
    {
        $this->boot($driver);

        $users = orm_user::query()->with([
            'posts.comments' => fn (builder $q) => $q->where('body', 'c2'),
        ])->order_by('id')->get()->get_items();

        // A closure filtra comments, não posts: Ana continua com os 2 posts.
        $this->assertSame(['A1', 'A2'], $this->names($users[0]->posts, 'title'));
        $this->assertSame(['c2'], $this->names($users[0]->posts->first()->comments, 'body'));
    }

    #[DataProvider('drivers')]
    public function test_base_closure_and_select_without_foreign_key(string $driver): void
    {
        $this->boot($driver);

        $users = orm_user::query()->with([
            'posts' => fn (builder $q) => $q->where('active', 1)->select('id', 'title'),
        ])->order_by('id')->get()->get_items();

        // O select não inclui user_id: o pareamento continua correto porque é feito pelo banco.
        $this->assertSame([['A1'], ['B1'], []], array_map(fn ($u) => $this->names($u->posts, 'title'), $users));
    }

    #[DataProvider('drivers')]
    public function test_match_columns_do_not_leak_into_models(string $driver): void
    {
        $this->boot($driver);

        $user = orm_user::query()->with('posts', 'roles')->where('id', 1)->get()->first();

        foreach ([...$user->posts->get_items(), ...$user->roles->get_items()] as $related) {
            foreach (array_keys($related->get_attributes()) as $key) {
                $this->assertStringStartsNotWith('mucrm_', $key);
            }

            $this->assertFalse($related->is_dirty(), 'Remover as colunas não pode marcar o model como alterado.');
        }

        $this->assertStringNotContainsString('mucrm_', json_encode($user));
    }

    #[DataProvider('drivers')]
    public function test_pivot_columns_do_not_override_related_ids(string $driver): void
    {
        $this->boot($driver);

        $user = orm_user::query()->with('roles')->where('id', 1)->get()->first();
        $this->assertSame([1, 3], array_map(fn ($r) => (int) $r->id, $user->roles->get_items()));

        $lazy = orm_user::query()->where('id', 1)->get()->first();
        $this->assertSame([1, 3], array_map(fn ($r) => (int) $r->id, $lazy->roles->get_items()));
    }

    #[DataProvider('drivers')]
    public function test_eager_respects_database_comparison_semantics(string $driver): void
    {
        $this->boot($driver);

        $accounts = orm_account::query()->with('contacts', 'contacts_binary', 'contacts_padded')->order_by('account_code')->get()->get_items();
        $byId     = [];

        foreach ($accounts as $account) {
            $byId[$account->account_code] = $account;
        }

        // Coluna NOCASE (como *_ci / CI_AS): 'ADMIN' e 'admin' pertencem à conta 'admin'.
        $this->assertSame(['MariaLima', 'Elisa'], $this->names($byId['admin']->contacts, 'Name'));
        // Coluna binária: só a grafia exata.
        $this->assertSame(['Elisa'], $this->names($byId['admin']->contacts_binary, 'Name'));
        // Coluna que ignora espaços à direita (CHAR no SQL Server): 'admin   ' = 'admin'.
        $this->assertSame(['Pad'], $this->names($byId['admin']->contacts_padded, 'Name'));
        $this->assertCount(0, $byId['guest']->contacts);

        // O eager devolve exatamente o mesmo que o lazy, conta a conta.
        foreach ($byId as $id => $eager) {
            $lazy = orm_account::query()->where('account_code', $id)->get()->first();

            $this->assertSame($this->names($lazy->contacts, 'Name'), $this->names($eager->contacts, 'Name'));
            $this->assertSame($this->names($lazy->contacts_binary, 'Name'), $this->names($eager->contacts_binary, 'Name'));
            $this->assertSame($this->names($lazy->contacts_padded, 'Name'), $this->names($eager->contacts_padded, 'Name'));
        }
    }

    public function test_belongs_to_respects_owner_column_semantics(): void
    {
        $this->boot('mysql');

        // accounts.account_code é binária: 'ADMIN' não encontra 'admin' — nem no lazy, nem no eager.
        $eager = orm_contact::query()->with('account')->order_by('Name')->get()->get_items();

        foreach ($eager as $char) {
            $lazy = orm_contact::query()->where('Name', $char->Name)->first();

            $this->assertSame($lazy->account?->account_code, $char->account?->account_code, "Divergência em {$char->Name}");
        }
    }

    #[DataProvider('drivers')]
    public function test_large_parent_sets_are_loaded_in_chunks(string $driver): void
    {
        $this->boot($driver);

        for ($id = 100; $id < 350; $id++) {
            $this->pdo->exec("INSERT INTO users VALUES ({$id}, 'u{$id}')");
            $this->pdo->exec("INSERT INTO posts VALUES ({$id}, {$id}, 'p{$id}', 1)");
        }

        $queries = $this->count_queries(function () use (&$users) {
            $users = orm_user::query()->with('posts')->get();
        });

        // 253 usuários → 1 consulta de users + 3 blocos de 100 chaves.
        $this->assertSame(4, $queries);

        foreach ($users as $user) {
            $expected = (int) $user->id >= 100 ? ['p' . $user->id] : null;

            if ($expected) {
                $this->assertSame($expected, $this->names($user->posts, 'title'));
            }
        }
    }

    #[DataProvider('drivers')]
    public function test_parents_without_keys_do_not_query(string $driver): void
    {
        $this->boot($driver);

        $new = new orm_user(['name' => 'Sem id']);

        $queries = $this->count_queries(function () use ($new) {
            $new->load('posts', 'profile');
        });

        $this->assertSame(0, $queries);
        $this->assertCount(0, $new->posts);
        $this->assertNull($new->profile);
    }

    public function test_unknown_relation_in_with_still_throws(): void
    {
        $this->boot('mysql');

        // builder@get registra o erro no log antes de relançar: preserva o log do projeto.
        $log    = dirname(__DIR__, 2) . '/storage/logs/mucrm.log';
        $backup = is_file($log) ? file_get_contents($log) : null;

        try {
            orm_user::query()->with('nada')->get();
            $this->fail('with() com relação inexistente deveria lançar exceção.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Relação [nada] não definida', $e->getMessage());
        } finally {
            if ($backup === null) {
                @unlink($log);
            } else {
                file_put_contents($log, $backup);
            }
        }
    }

    #[DataProvider('drivers')]
    public function test_comments_and_roles_inverse_relations(string $driver): void
    {
        $this->boot($driver);

        $comments = orm_comment::query()->with('post.user')->order_by('id')->get()->get_items();
        $this->assertSame(['Ana', 'Ana', 'Bia'], array_map(fn ($c) => $c->post->user->name, $comments));

        $roles = orm_role::query()->with('users')->order_by('id')->get()->get_items();
        $this->assertSame([['Ana'], ['Bia'], ['Ana']], array_map(fn ($r) => $this->names($r->users), $roles));
    }
}
