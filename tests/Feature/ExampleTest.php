<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_redirects_to_admin_login(): void
    {
        $this->get('/')->assertRedirect(route('admin.login'));
    }

    public function test_public_pages_do_not_expose_the_framework_version(): void
    {
        config(['app.debug' => false]);

        foreach (['/', '/admin/login', '/up', '/khong-ton-tai'] as $path) {
            $this->get($path)
                ->assertDontSee(app()->version())
                ->assertDontSee('laravel.com');
        }
    }
}
