<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        // With no game on the table, home goes to the queue, which renders.
        $this->get('/')->assertRedirect(route('queue.index'));
        $this->get(route('queue.index'))->assertOk();
    }
}
