<?php

namespace Tests;

use App\Versus\Presence;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\FakePresence;

abstract class TestCase extends BaseTestCase
{
    /** Who is online on the realtime server: nobody, until a test says so. */
    public FakePresence $presence;

    /** Where catalogue:fetch writes its raw runs in this test (config catalogue.runs_path); removed in tearDown. */
    private string $catalogueRunsPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches Wikidata (or any other host) and none waits: requests are faked, Sleep is recorded.
        Http::preventStrayRequests();
        Sleep::fake();
        $this->app->instance(Presence::class, $this->presence = new FakePresence);
        // db:seed runs CatalogueSeeder: tests load the empty fixture snapshot unless they point it elsewhere.
        config(['content.catalogue_path' => base_path('tests/Fixtures/catalogue/empty')]);
        // db:seed also runs StepByStepGeneratedSeeder: tests sync the empty fixture file, never the committed one.
        config(['content.generated_path' => base_path('tests/Fixtures/generated/empty')]);
        // catalogue:fetch writes its raw run (SPARQL answers) under config('catalogue.runs_path'): never the real
        // storage/app/catalogue-runs, where 127 test runs once left their fixture answers.
        $this->catalogueRunsPath = storage_path('framework/testing/catalogue-runs-'.Str::random(10));
        config(['catalogue.runs_path' => $this->catalogueRunsPath]);
    }

    protected function tearDown(): void
    {
        if ($this->catalogueRunsPath !== '') {
            File::deleteDirectory($this->catalogueRunsPath);
        }

        parent::tearDown();
    }
}
