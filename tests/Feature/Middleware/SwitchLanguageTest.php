<?php

namespace Tests\Feature\Middleware;

use Tests\TestCase;

/**
 * Class SwitchLanguageTest.
 *
 * @extends TestCase
 */
class SwitchLanguageTest extends TestCase
{
    public function test_the_language_can_be_switched()
    {
        $response = $this->get('/lang/de');

        $response->assertSessionHas('locale', 'de');
    }
}
