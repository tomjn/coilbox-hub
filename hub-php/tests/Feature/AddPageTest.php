<?php

namespace Tests\Feature;

use Tests\TestCase;

/** `/add`, the page that says games and maps come from Coilbox. */
class AddPageTest extends TestCase
{
    public function test_it_explains_sending_from_coilbox_and_claiming(): void
    {
        $this->get('/add')
            ->assertOk()
            ->assertSee('<title>Add your game, map, widget or skin', false)
            ->assertSee('Share your maps and games')
            ->assertSee('Request ownership')
            ->assertSee('href="/sign-in"', false);
    }

    public function test_it_explains_adding_a_widget(): void
    {
        $this->get('/add')
            ->assertOk()
            ->assertSee('href="/widgets/new"', false)
            ->assertSee('https://')
            ->assertSee('-- @updateURL')
            ->assertSee('Request ownership');
    }

    public function test_it_explains_adding_a_skin(): void
    {
        $this->get('/add')
            ->assertOk()
            ->assertSee('href="/skins/new"', false)
            ->assertSee('skin.json');
    }
}
