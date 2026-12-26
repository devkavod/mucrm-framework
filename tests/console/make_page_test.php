<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\make_page_command;
use MUCRM\engine\core\config;

class make_page_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function make(string ...$args): array
    {
        return $this->run_command(make_page_command::class, 'make:page', ...$args);
    }

    public function test_php_stack_creates_snake_case_view(): void
    {
        config::set('system.stack', 'php');

        [$code, $output] = $this->make('Admin/UserProfile');

        $this->assertSame(0, $code, $output);
        $view = $this->read('themes/default/admin/user_profile.mucrm.php');

        $this->assertStringContainsString("return \$this->view('admin.user_profile', [...]);", $view);
        $this->assertStringContainsString('<h1>User profile</h1>', $view);
        $this->assertStringContainsString("In the handler: return \$this->view('admin.user_profile', [...]);", $output);
    }

    public function test_default_stack_is_php(): void
    {
        $this->assertSame(0, $this->make('home')[0]);
        $this->read('themes/default/home.mucrm.php');
    }

    public function test_view_goes_to_active_theme(): void
    {
        config::set('system.stack', 'php');
        config::set('system.theme', 'loja');

        $this->assertSame(0, $this->make('Home')[0]);
        $this->read('themes/loja/home.mucrm.php');
    }

    public function test_shared_theme_folder_is_respected(): void
    {
        config::set('system.stack', 'php');
        $this->put('themes/panels/admin/_layouts/app.mucrm.php', '');

        [$code, $output] = $this->make('panels/admin/Reports');

        $this->assertSame(0, $code, $output);
        $this->read('themes/panels/admin/reports.mucrm.php');
    }

    public function test_vue_page_in_pascal_case(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.js', '');

        [$code, $output] = $this->make('customers/show_item');
        $page = $this->read('themes/default/vue/pages/customers/ShowItem.vue');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("return inertia('customers/ShowItem', [...]);", $output);
        $this->assertStringStartsWith("<script setup>\nimport { Head } from '@inertiajs/vue3'", $page);
        $this->assertStringContainsString('defineProps({', $page);
    }

    public function test_vue_typescript(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.ts', '');

        $this->assertSame(0, $this->make('Home')[0]);
        $this->assertStringStartsWith('<script setup lang="ts">', $this->read('themes/default/vue/pages/Home.vue'));
    }

    public function test_react_page(): void
    {
        config::set('system.stack', 'react');
        $this->put('themes/default/react/app.jsx', '');

        $this->assertSame(0, $this->make('UserProfile')[0]);
        $this->assertStringContainsString('export default function UserProfile(props)', $this->read('themes/default/react/pages/UserProfile.jsx'));
        $this->assertStringContainsString('UserProfile.layout = (page) => <AppLayout>', $this->read('themes/default/react/pages/UserProfile.jsx'));
    }

    public function test_react_typescript_page(): void
    {
        config::set('system.stack', 'react');
        $this->put('themes/default/react/app.tsx', '');

        $this->assertSame(0, $this->make('UserProfile')[0]);
        $page = $this->read('themes/default/react/pages/UserProfile.tsx');

        // Sem o tipo, o tsc com strict recusa o parâmetro do layout.
        $this->assertStringStartsWith("import type { ReactNode } from 'react'\n", $page);
        $this->assertStringContainsString('UserProfile.layout = (page: ReactNode) => <AppLayout>', $page);
    }

    public function test_pages_follow_the_theme_with_the_entry(): void
    {
        config::set('system.stack', 'vue');
        config::set('system.theme', 'so_views');
        $this->put('themes/default/vue/app.js', '');

        $this->assertSame(0, $this->make('Home')[0]);
        $this->read('themes/default/vue/pages/Home.vue');
    }

    public function test_module_pages(): void
    {
        config::set('system.stack', 'php');
        $this->assertSame(0, $this->make('Home', '--module=blog')[0]);
        $this->read('app/modules/blog/views/home.mucrm.php');

        config::set('system.stack', 'react');
        [$code, $output] = $this->make('Home', '--module=blog');
        $this->assertSame(0, $code, $output);
        $this->read('app/modules/blog/views/react/Home.jsx');
        $this->assertStringContainsString("inertia('blog::Home', [...])", $output);
    }

    public function test_never_overwrites(): void
    {
        config::set('system.stack', 'php');
        $this->put('themes/default/about.mucrm.php', 'minha');

        [$code, $output] = $this->make('About');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('- themes/default/about.mucrm.php', $output);
        $this->assertStringEndsWith('No file was changed.', $output);
        $this->assertSame('minha', $this->read('themes/default/about.mucrm.php'));
    }

    public function test_invalid_names(): void
    {
        $this->assertSame(1, $this->make()[0]);
        $this->assertSame(1, $this->make('a', 'b')[0]);
        $this->assertSame(1, $this->make('../x')[0]);
        $this->assertSame(1, $this->make('9lives')[0]);
        $this->assertSame(1, $this->make('Home', '--vue')[0], 'A stack vem do config, não de opção.');
    }
}
