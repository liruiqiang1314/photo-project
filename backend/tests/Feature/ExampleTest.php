<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_root_redirects_to_login_when_private(): void
    {
        $response = $this->get('/');
        $response->assertRedirect(); // 未登录 → 跳登录页（全站私有）
    }
}
