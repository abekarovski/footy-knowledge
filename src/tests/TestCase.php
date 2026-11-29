<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches Wikidata (or any other host) and none waits: requests are faked, Sleep is recorded.
        Http::preventStrayRequests();
        Sleep::fake();
        // db:seed runs CatalogueSeeder: tests load the empty fixture snapshot unless they point it elsewhere.
        config(['content.catalogue_path' => base_path('tests/Fixtures/catalogue/empty')]);
    }
}
