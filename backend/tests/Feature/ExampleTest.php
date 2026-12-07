<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_session_issues_csrf_token(): void
    {
        $this->getJson('/api/session')->assertOk()->assertJsonStructure(['csrf_token', 'user']);
    }
}
