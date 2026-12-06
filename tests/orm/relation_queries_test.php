<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\builder;
use MUCRM\Tests\orm\models\{orm_post, orm_profile, orm_user};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Consultas personalizadas pelos métodos de relação, where_has e SQL quando o pai não tem chave.
 */
class relation_queries_test extends orm_case
{
    #[DataProvider('drivers')]
    public function test_custom_queries_through_relation_methods(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $this->assertSame(['A1'], $this->names($user->posts()->where('active', 1)->get(), 'title'));
        $this->assertSame(['A2', 'A1'], $this->names($user->posts()->order_by('id', 'DESC')->get(), 'title'));
        $this->assertSame(['A2'], $this->names($user->posts()->where_like('title', '%2')->get(), 'title'));
        $this->assertSame(['vip'], $this->names($user->roles()->where('roles.name', 'vip')->get()));
        $this->assertSame(1, $user->posts()->where('active', 0)->count());
    }

    public function test_relation_method_first_and_create(): void
    {
        $this->boot('mysql');
        $user = orm_user::query()->where('id', 3)->first();

        $post = $user->posts()->create(['title' => 'C1', 'active' => 1]);

        $this->assertSame('3', (string) $post->user_id);
        $this->assertSame('C1', $user->posts()->first()->title);
    }

    #[DataProvider('drivers')]
    public function test_where_has_and_where_doesnt_have(string $driver): void
    {
        $this->boot($driver);

        $withActive = orm_user::query()->where_has('posts', fn (builder $q) => $q->where('active', 1))->order_by('id')->get();
        $this->assertSame(['Ana', 'Bia'], $this->names($withActive));

        $withoutPosts = orm_user::query()->where_doesnt_have('posts')->get();
        $this->assertSame(['Caio'], $this->names($withoutPosts));

        // belongs_to_many: antes comparava a pivô com ela mesma e retornava todos.
        $vips = orm_user::query()->where_has('roles', fn (builder $q) => $q->where('roles.name', 'vip'))->get();
        $this->assertSame(['Ana'], $this->names($vips));

        $noRoles = orm_user::query()->where_doesnt_have('roles')->get();
        $this->assertSame(['Caio'], $this->names($noRoles));

        $postsOfBia = orm_post::query()->where_has('user', fn (builder $q) => $q->where('name', 'Bia'))->get();
        $this->assertSame(['B1'], $this->names($postsOfBia, 'title'));
    }

    #[DataProvider('drivers')]
    public function test_parent_without_key_generates_valid_sql(string $driver): void
    {
        $this->boot($driver);

        $new = new orm_user(['name' => 'Sem id']);

        // Antes: where('1', '=', '0') → [1] = ? (coluna inexistente no SQL Server e no MySQL).
        foreach ([$new->posts(), $new->roles()] as $relation) {
            $sql = $relation->to_sql();

            $this->assertStringContainsString('1 = 0', $sql);
            $this->assertStringNotContainsString('[1]', $sql);
            $this->assertStringNotContainsString('`1`', $sql);
        }

        $this->assertCount(0, $new->posts()->get());
        $this->assertCount(0, $new->roles()->get());

        $profile = new orm_profile(['bio' => 'sem dono']);
        $this->assertStringContainsString('1 = 0', $profile->user()->to_sql());
    }

    public function test_has_one_without_key_no_longer_matches_zero_foreign_keys(): void
    {
        $this->boot('mysql');
        $this->pdo->exec("INSERT INTO profiles VALUES (9, 0, 'perfil órfão com user_id 0')");

        $new = new orm_user(['name' => 'Sem id']);

        // Antes: where(user_id, '=', '0') casava o perfil órfão.
        $this->assertNull($new->profile()->get());
    }

    #[DataProvider('drivers')]
    public function test_belongs_to_many_joins_pivot_only_once(string $driver): void
    {
        $this->boot($driver);
        $user = orm_user::query()->where('id', 1)->get()->first();

        $relation = $user->roles();
        $relation->add_eager_constraints([$user]);

        $this->assertSame(1, substr_count($relation->to_sql(), 'JOIN'));
    }
}
