<?php

namespace Tests;

use App\Versus\Presence;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\FakePresence;

abstract class TestCase extends BaseTestCase
{
    /** Who is online on the realtime server: nobody, until a test says so. */
    public FakePresence $presence;

    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches Wikidata (or any other host) and none waits: requests are faked, Sleep is recorded.
        Http::preventStrayRequests();
        Sleep::fake();
        $this->app->instance(Presence::class, $this->presence = new FakePresence);
        // db:seed runs CatalogueSeeder: tests load the empty fixture snapshot unless they point it elsewhere.
        config(['content.catalogue_path' => base_path('tests/Fixtures/catalogue/empty')]);
    }
}
