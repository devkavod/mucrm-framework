<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\Tests\orm\models\{orm_post, orm_user};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * model::load(), model::load_missing() e collection::load() / load_missing().
 */
class load_test extends orm_case
{
    #[DataProvider('drivers')]
    public function test_model_load_always_reloads(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $user->load('posts');
        $this->pdo->exec("INSERT INTO posts VALUES (50, 1, 'A3', 1)");

        $queries = $this->count_queries(fn () => $user->load('posts'));

        $this->assertSame(1, $queries);
        $this->assertSame(['A1', 'A2', 'A3'], $this->names($user->posts, 'title'));
    }

    #[DataProvider('drivers')]
    public function test_model_load_accepts_nested_paths_and_closures(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $user->load(['posts' => fn (builder $q) => $q->where('active', 1), 'posts.comments']);

        $this->assertSame(['A1'], $this->names($user->posts, 'title'));
        $this->assertSame(['c1', 'c2'], $this->names($user->posts->first()->comments, 'body'));
    }

    #[DataProvider('drivers')]
    public function test_model_load_ignores_unknown_relations_like_before(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $user->load('nada', 'posts');

        $this->assertTrue($user->relation_loaded('posts'));
        $this->assertFalse($user->relation_loaded('nada'));
    }

    #[DataProvider('drivers')]
    public function test_model_load_missing_skips_loaded_relations(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();
        $user->load('posts');

        $this->assertSame(0, $this->count_queries(fn () => $user->load_missing('posts')));
        $this->assertSame(1, $this->count_queries(fn () => $user->load_missing('posts', 'roles')));

        // Aninhado: reaproveita posts e carrega só comments.
        $this->assertSame(1, $this->count_queries(fn () => $user->load_missing('posts.comments')));
        $this->assertSame(['c1', 'c2'], $this->names($user->posts->first()->comments, 'body'));
        $this->assertSame(0, $this->count_queries(fn () => $user->load_missing('posts.comments')));
    }

    #[DataProvider('drivers')]
    public function test_collection_load_runs_one_query_for_all_models(string $driver): void
    {
        $this->boot($driver);
        $posts = orm_post::query()->order_by('id')->get();

        $queries = $this->count_queries(fn () => $posts->load('user', 'comments'));

        $this->assertSame(2, $queries);
        $this->assertSame(['Ana', 'Ana', 'Bia'], array_map(fn ($p) => $p->user->name, $posts->get_items()));
        $this->assertSame([2, 0, 1], array_map(fn ($p) => count($p->comments), $posts->get_items()));
    }

    #[DataProvider('drivers')]
    public function test_collection_load_missing_only_loads_what_is_missing(string $driver): void
    {
        $this->boot($driver);
        $users = orm_user::query()->order_by('id')->get();
        $items = $users->get_items();

        $items[0]->load('posts');

        $this->pdo->reset_statements();
        $users->load_missing('posts');
        $sql = $this->pdo->statements;

        $this->assertCount(1, $sql);
        $this->assertSame(2, substr_count($sql[0], 'CASE WHEN'), 'Só os 2 usuários sem posts entram na consulta.');
        $this->assertSame([2, 1, 0], array_map(fn ($u) => count($u->posts), $items));
    }

    #[DataProvider('drivers')]
    public function test_nested_collection_load(string $driver): void
    {
        $this->boot($driver);
        $users = orm_user::query()->order_by('id')->get()->load('posts.comments');

        $comments = [];

        foreach ($users as $user) {
            foreach ($user->posts as $post) {
                $comments[$post->title] = $this->names($post->comments, 'body');
            }
        }

        $this->assertSame(['A1' => ['c1', 'c2'], 'A2' => [], 'B1' => ['c3']], $comments);
    }

    public function test_generic_collections_are_not_affected(): void
    {
        $plain = collect([1, 2, 3]);

        $this->assertSame($plain, $plain->load('qualquer'));
        $this->assertSame($plain, $plain->load_missing('qualquer'));
        $this->assertSame([1, 2, 3], $plain->get_items());

        $empty = new collection();
        $this->assertSame(0, $empty->load('posts')->count());

        $mixed = collect([['name' => 'array'], (object) ['name' => 'objeto']]);
        $this->assertSame(2, $mixed->load('posts')->count());
        $this->assertSame(['array', 'objeto'], $mixed->pluck('name'));
    }

    #[DataProvider('drivers')]
    public function test_collection_with_mixed_model_classes(string $driver): void
    {
        $this->boot($driver);

        $mixed = new collection([
            orm_user::query()->where('id', 1)->get()->first(),
            orm_post::query()->where('id', 3)->get()->first(),
        ]);

        $mixed->load('profile');

        $this->assertSame('bio ana', $mixed[0]->profile->bio);
        $this->assertFalse($mixed[1]->relation_loaded('profile'), 'orm_post não tem profile: ignorado.');
    }
}
