<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // La compilación del frontend no va en el repositorio. Lo que se prueba
        // aquí es PHP, y tiene que poder probarse sin haber compilado.
        $this->withoutVite();
    }
}
