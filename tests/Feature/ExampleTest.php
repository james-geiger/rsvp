<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_root_url_sends_visitors_to_sign_in(): void
    {
        $this->get('/')->assertRedirect('/events');
        $this->get('/events')->assertRedirect(route('login'));
    }
}
