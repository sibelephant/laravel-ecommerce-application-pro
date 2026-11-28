<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiAuthTest extends TestCase
{
    public function test_the_user_api_requires_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }
}
