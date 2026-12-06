<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\eloquent\relations\has_many;
use MUCRM\Tests\orm\models\{orm_user, orm_user_allow_lazy, orm_user_strict};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lazy loading por propriedade, cache da relação e a trava contra N+1.
 */
class lazy_loading_test extends orm_case
{
    #[DataProvider('drivers')]
    public function test_property_loads_relation_once_and_reuses_it(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $queries = $this->count_queries(function () use ($user) {
            $first  = $user->posts;
            $second = $user->posts;

            $this->assertInstanceOf(collection::class, $first);
            $this->assertSame($first, $second);
            $this->assertSame(['A1', 'A2'], $this->names($first, 'title'));
        });

        $this->assertSame(1, $queries, 'A segunda leitura deve usar a relação em memória.');
        $this->assertTrue($user->relation_loaded('posts'));
    }

    public function test_has_one_and_belongs_to_lazy(): void
    {
        $this->boot('mysql');
        $user = orm_user::query()->where('id', 1)->first();

        $this->assertSame('bio ana', $user->profile->bio);
        $this->assertSame('Ana', $user->profile->user->name);

        $caio = orm_user::query()->where('id', 3)->first();
        $this->assertNull($caio->profile);
        $this->assertTrue($caio->relation_loaded('profile'));
    }

    #[DataProvider('drivers')]
    public function test_method_returns_query_and_property_returns_data(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $this->assertInstanceOf(has_many::class, $user->posts());
        $this->assertSame(['A1'], $this->names($user->posts()->where('active', 1)->get(), 'title'));
        $this->assertFalse($user->relation_loaded('posts'), 'Consultar pelo método não preenche a propriedade.');
    }

    public function test_debug_allows_lazy_loading_on_single_models(): void
    {
        $this->boot('mysql');
        model::strict_mode(true);

        $user = orm_user::query()->where('id', 1)->first();

        $this->assertFalse($user->is_batch_hydrated());
        $this->assertCount(2, $user->posts);
    }

    #[DataProvider('drivers')]
    public function test_debug_blocks_lazy_loading_on_models_from_lists(string $driver): void
    {
        $this->boot($driver);
        model::strict_mode(true);

        $users = orm_user::query()->order_by('id')->get();
        $this->assertTrue($users->first()->is_batch_hydrated());

        $this->expectExceptionMessage('Lazy loading bloqueado para [posts]');
        $users->first()->posts;
    }

    #[DataProvider('drivers')]
    public function test_single_result_list_is_not_blocked(string $driver): void
    {
        $this->boot($driver);
        model::strict_mode(true);

        $users = orm_user::query()->where('id', 1)->get();

        $this->assertFalse($users->first()->is_batch_hydrated());
        $this->assertCount(2, $users->first()->posts);
    }

    #[DataProvider('drivers')]
    public function test_lists_work_with_eager_loading_or_collection_load_in_debug(string $driver): void
    {
        $this->boot($driver);
        model::strict_mode(true);

        $users = orm_user::query()->with('posts')->order_by('id')->get();
        $this->assertSame([2, 1, 0], array_map(fn ($u) => count($u->posts), $users->get_items()));

        $users = orm_user::query()->order_by('id')->get()->load('posts');
        $this->assertSame([2, 1, 0], array_map(fn ($u) => count($u->posts), $users->get_items()));
    }

    #[DataProvider('drivers')]
    public function test_allow_lazy_and_non_debug_mode(string $driver): void
    {
        $this->boot($driver);
        model::strict_mode(true);

        $users = orm_user_allow_lazy::query()->order_by('id')->get();
        $this->assertCount(2, $users->first()->posts, 'allowLazy libera a relação mesmo em lista.');

        model::strict_mode(false);
        $users = orm_user::query()->order_by('id')->get();
        $this->assertCount(2, $users->first()->posts, 'Fora do debug o lazy loading continua liberado.');
    }

    public function test_explicit_prevent_lazy_loading_still_blocks_single_models(): void
    {
        $this->boot('mysql');

        $user = orm_user_strict::query()->where('id', 1)->first();

        $this->expectExceptionMessage('Lazy loading bloqueado');
        $user->posts;
    }

    public function test_isset_and_empty_understand_relations(): void
    {
        $this->boot('mysql');

        $ana  = orm_user::query()->where('id', 1)->first();
        $caio = orm_user::query()->where('id', 3)->first();

        $this->assertTrue(isset($ana->name));
        $this->assertTrue(isset($ana->profile), 'isset carrega a relação ainda não carregada.');
        $this->assertTrue($ana->relation_loaded('profile'));
        $this->assertFalse(isset($caio->profile), 'has_one sem registro = null.');
        $this->assertFalse(empty($ana->posts));
        $this->assertSame('bio ana', $ana->profile->bio ?? 'padrão');
        $this->assertSame('padrão', $caio->profile->bio ?? 'padrão');
        $this->assertFalse(isset($ana->display_name), 'Método comum não é tratado como relação.');
        $this->assertFalse(isset($ana->inexistente));
    }

    #[DataProvider('drivers')]
    public function test_isset_does_not_throw_when_lazy_loading_is_blocked(string $driver): void
    {
        $this->boot($driver);
        model::strict_mode(true);

        $user = orm_user::query()->order_by('id')->get()->first();

        $this->assertFalse(isset($user->posts));
        $this->assertSame('x', $user->posts ?? 'x');
        $this->assertFalse($user->relation_loaded('posts'));
    }
}
