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

    public function test_no_answer_may_be_stored_by_a_proxy(): void
    {
        foreach (['/', '/up', '/api/v1/ping'] as $uri) {
            $cc = $this->get($uri)->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cc, $uri);
            $this->assertStringContainsString('private', $cc, $uri);
        }
    }
}
