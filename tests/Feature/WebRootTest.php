<?php

namespace Tests\Feature;

use Tests\TestCase;

class WebRootTest extends TestCase
{
    public function test_no_public_pages_but_health_check_answers(): void
    {
        $this->get('/')->assertNotFound();
        $this->get('/up')->assertOk();
    }
}
