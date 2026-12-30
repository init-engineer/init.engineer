<?php

namespace Tests\Feature\Frontend;

use Tests\TestCase;

/**
 * Class HomeTest.
 *
 * @extends TestCase
 */
class HomeTest extends TestCase
{
    public function test_the_home_page_exists()
    {
        $this->get('/')->assertOk();
    }
}
