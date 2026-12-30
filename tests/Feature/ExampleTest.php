<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_health_endpoint_responds(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJson(['status' => 'ok']);
    }

    public function test_there_is_no_public_web_page(): void
    {
        $this->get('/')->assertNotFound();
    }

    /** The framework's own /storage/{path} routes must stay disabled. */
    public function test_private_disk_has_no_framework_routes(): void
    {
        $this->assertFalse(app('router')->has('storage.local'));
        $this->assertFalse(app('router')->has('storage.local.upload'));
    }
}
