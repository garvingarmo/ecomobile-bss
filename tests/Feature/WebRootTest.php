<?php

namespace Tests\Feature;

use Tests\TestCase;

class WebRootTest extends TestCase
{
    public function test_root_goes_to_the_staff_sign_in_and_health_answers(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/up')->assertOk();
        $this->get('/nothing-here')->assertNotFound();
    }

    public function test_no_answer_may_be_stored_by_a_proxy(): void
    {
        foreach (['/', '/login', '/up', '/api/v1/ping'] as $uri) {
            $cc = $this->get($uri)->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cc, $uri);
            $this->assertStringContainsString('private', $cc, $uri);
        }
    }
}
