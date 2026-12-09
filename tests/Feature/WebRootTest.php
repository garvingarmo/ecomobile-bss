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

    public function test_nothing_may_be_indexed_by_search_engines_or_ai(): void
    {
        foreach (['/', '/login', '/up', '/api/v1/ping', '/nothing-here'] as $uri) {
            $tag = (string) $this->get($uri)->headers->get('X-Robots-Tag');
            foreach (['noindex', 'nofollow', 'noarchive', 'noai'] as $word) {
                $this->assertStringContainsString($word, $tag, $uri);
            }
        }
        $this->get('/login')->assertSee('<meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate, noai, noimageai">', false);

        $robots = file_get_contents(public_path('robots.txt'));
        $this->assertMatchesRegularExpression('/User-agent: \*\nDisallow: \/\n/', $robots);
        foreach (['GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot', 'PerplexityBot'] as $bot) {
            $this->assertStringContainsString("User-agent: {$bot}\nDisallow: /", $robots);
        }
        $this->assertStringContainsString('X-Robots-Tag "noindex', file_get_contents(public_path('.htaccess')));
    }
}
