<?php

namespace MUCRM\Tests\orm;

use MUCRM\Tests\orm\models\{orm_post, orm_user, orm_user_hidden};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * to_array()/JSON de models com relações.
 */
class serialization_test extends orm_case
{
    #[DataProvider('drivers')]
    public function test_nested_relations_are_serialized(string $driver): void
    {
        $this->boot($driver);

        $user  = orm_user::query()->with('posts.comments', 'profile', 'roles')->where('id', 1)->get()->first();
        $array = $user->to_array();

        $this->assertSame('Ana', $array['name']);
        $this->assertIsArray($array['posts']);
        $this->assertSame('A1', $array['posts'][0]['title']);
        $this->assertSame(['c1', 'c2'], array_column($array['posts'][0]['comments'], 'body'));
        $this->assertSame('bio ana', $array['profile']['bio']);
        $this->assertSame(['admin', 'vip'], array_column($array['roles'], 'name'));

        $this->assertSame(json_decode(json_encode($array), true), json_decode(json_encode($user), true));
    }

    #[DataProvider('drivers')]
    public function test_shared_related_model_is_serialized_in_every_parent(string $driver): void
    {
        $this->boot($driver);

        // Os dois posts da Ana apontam para a MESMA instância de user (belongs_to).
        $posts = orm_post::query()->with('user')->where('user_id', 1)->order_by('id')->get();
        $json  = json_decode(json_encode($posts), true);

        $this->assertSame(['Ana', 'Ana'], array_column(array_column($json, 'user'), 'name'));
    }

    #[DataProvider('drivers')]
    public function test_cycles_are_interrupted(string $driver): void
    {
        $this->boot($driver);

        $user = orm_user::query()->with('posts')->where('id', 1)->get()->first();

        foreach ($user->posts as $post) {
            $post->set_relation('user', $user); // ciclo: user → posts → user
        }

        $array = $user->to_array();

        $this->assertSame([], $array['posts'][0]['user'], 'O ancestral repetido vira [] em vez de recursão infinita.');
        $this->assertSame('A1', $array['posts'][0]['title']);
    }

    #[DataProvider('drivers')]
    public function test_hidden_relations_are_omitted(string $driver): void
    {
        $this->boot($driver);

        $user = orm_user_hidden::query()->with('posts', 'profile')->where('id', 1)->get()->first();
        $array = $user->to_array();

        $this->assertArrayNotHasKey('posts', $array);
        $this->assertArrayHasKey('profile', $array);
    }

    #[DataProvider('drivers')]
    public function test_collection_json_matches_previous_array_format(string $driver): void
    {
        $this->boot($driver);

        $user = orm_user::query()->with('posts')->where('id', 1)->get()->first();

        // has_many agora é Collection; o JSON continua uma lista, igual ao array de antes.
        $this->assertSame(
            json_encode(array_map(fn ($p) => $p->to_array(), $user->posts->get_items())),
            json_encode($user->posts)
        );
    }
}
