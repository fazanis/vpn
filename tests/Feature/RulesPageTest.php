<?php

namespace Tests\Feature;

use Tests\TestCase;

class RulesPageTest extends TestCase
{
    public function test_guest_can_find_refund_instructions(): void
    {
        config(['services.refund_email' => 'refund@example.org']);

        $this->get('/')->assertOk()->assertSee(route('rules'));
        $this->get('/rules')->assertOk()
            ->assertSee('Как подать заявление')
            ->assertSee('mailto:refund@example.org');
    }
}
