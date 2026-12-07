<?php

use App\Content\Generation\StepByStepFile;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\CatalogueFixture;

// content:audit-step-by-step (#135): the audit tables of a generated file, a Before column from a second file, and, for
// the new format, the check of every first clue against the synced catalogue.

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/footy-sbs-audit-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
    CatalogueFixture::cleanup();
});

/**
 * A temp directory with a generated file of $items.
 *
 * @param  list<array<string, mixed>>  $items
 */
function sacDir(array $items): string
{
    $dir = sys_get_temp_dir().'/footy-sbs-audit-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir);
    File::put($dir.'/'.StepByStepFile::FILE, json_encode($items, JSON_THROW_ON_ERROR));

    return $dir;
}

/**
 * @param  list<array<string, mixed>>  $steps
 * @return array<string, mixed>
 */
function sacItem(string $kind, string $key, array $steps): array
{
    return ['key' => $key, 'kind' => $kind, 'answer' => 'Q1', 'name' => 'A', 'extra_aliases' => [], 'difficulty' => 1, 'tags' => [], 'steps' => $steps];
}

/** @return array<string, mixed> */
function sacStep(string $type, string $fact, string $text): array
{
    return ['type' => $type, 'rank' => 1, 'fact' => $fact, 'text' => $text, 'sources' => [['url' => 'https://www.wikidata.org/wiki/Q1', 'note' => 'Wikidata P54: q1$ABC']]];
}

/** @return list<array<string, mixed>> seven old-format steps of a stadium puzzle that open on its capacity */
function sacOldSteps(): array
{
    return [
        sacStep('capacity', 'capacity', 'Holds 900 spectators'),
        sacStep('opened', 'opened', 'Opened in 1923'),
        sacStep('club', 'club:Q1', 'Home of Alpha'),
        sacStep('club_founded', 'club_founded:Q1', 'Home of a club founded in 1878'),
        sacStep('confederation', 'confederation', 'Located in a UEFA country'),
        sacStep('nation', 'nation:Q21', 'Located in England'),
        sacStep('city', 'city', 'Located in Leeds'),
    ];
}

/**
 * A new-format stadium item: its first clue counts the stadiums opened in a year.
 *
 * @return array<string, mixed>
 */
function sacNewItem(string $key, int $year, int $candidates): array
{
    $steps = [
        [...sacStep('opened', 'opened', "Opened in $year"), 'keys' => []],
        [...sacStep('capacity', 'capacity', 'Holds 900 spectators'), 'keys' => []],
        [...sacStep('club', 'club:Q1', 'Home of Alpha'), 'keys' => ['entity:Q1']],
        [...sacStep('in_use', 'in_use', 'A home ground since 1950'), 'keys' => []],
        [...sacStep('place', 'place', 'Located in Leeds'), 'keys' => ['place']],
        [...sacStep('club_founded', 'club_founded:Q2', 'Home of a club founded in 1878'), 'keys' => []],
        [...sacStep('former_club', 'former_club:Q3', 'Former home of Beta'), 'keys' => ['entity:Q3']],
    ];

    return [...sacItem('stadium', $key, $steps), 'first' => ['match' => ['rule' => 'opened', 'year' => $year], 'candidates' => $candidates]];
}

/** Syncs two stadiums opened in 1923 and one in 1950. */
function sacSync(): void
{
    $stadium = fn (string $qid, string $name, int $opened) => [
        'qid' => $qid, 'name' => $name, 'nation' => null, 'city' => null, 'capacity' => 900, 'opened_year' => $opened, 'sitelinks' => 60,
    ];
    $lines = [
        'nations' => [],
        'stadiums' => [$stadium('Q990600', 'Grand Bowl', 1923), $stadium('Q990601', 'Shared Ground', 1923), $stadium('Q990602', 'Split Park', 1950)],
        'clubs' => [],
    ];
    $dir = CatalogueFixture::make(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();
}

it('prints the audit tables of an old-format file and exits 0', function () {
    $dir = sacDir([sacItem('stadium', 'stadium-q1', sacOldSteps())]);

    $this->artisan('content:audit-step-by-step', ['--path' => $dir])
        ->expectsOutputToContain('### Puzzles')
        ->expectsOutputToContain('| stadium | 1 |')
        ->expectsOutputToContain('| stadium capacity | 1 |')
        ->expectsOutputToContain('Old format (no first clue)')
        ->assertSuccessful();
});

it('prints a Before and an After column with --before', function () {
    $before = sacDir([sacItem('stadium', 'stadium-q1', sacOldSteps()), sacItem('stadium', 'stadium-q2', sacOldSteps())]);
    $after = sacDir([sacItem('stadium', 'stadium-q1', sacOldSteps())]);

    $this->artisan('content:audit-step-by-step', ['--path' => $after, '--before' => $before])
        ->expectsOutputToContain('| | Before | After |')
        ->expectsOutputToContain('| stadium | 2 | 1 |')
        ->assertSuccessful();
});

it('writes the tables to --out instead of printing them', function () {
    $dir = sacDir([sacItem('stadium', 'stadium-q1', sacOldSteps())]);
    $out = sys_get_temp_dir().'/footy-sbs-audit-'.bin2hex(random_bytes(6)).'/audit.md';

    $this->artisan('content:audit-step-by-step', ['--path' => $dir, '--out' => $out])->assertSuccessful();

    expect(File::get($out))->toContain('### Puzzles')->toContain('| stadium | 1 |');
});

it('fails on a directory without the file', function () {
    $this->artisan('content:audit-step-by-step', ['--path' => sys_get_temp_dir().'/footy-sbs-audit-none'])->assertFailed();
});

it('exits 0 when every first clue count matches the catalogue', function () {
    sacSync();
    $dir = sacDir([sacNewItem('stadium-q1', 1923, 2), sacNewItem('stadium-q2', 1950, 1)]);

    $this->artisan('content:audit-step-by-step', ['--path' => $dir])
        ->expectsOutputToContain('0 violations.')
        ->assertSuccessful();
});

it('exits 1 on a wrong first.candidates', function () {
    sacSync();
    $dir = sacDir([sacNewItem('stadium-q1', 1923, 1)]);

    $this->artisan('content:audit-step-by-step', ['--path' => $dir])
        ->expectsOutputToContain('stadium-q1: first: counted 2, stored 1')
        ->assertFailed();
});

it('exits 1 on a first clue true of more entities than first_clue_max_candidates', function () {
    sacSync();
    config(['content.step_by_step.first_clue_max_candidates' => 1]);
    $dir = sacDir([sacNewItem('stadium-q1', 1923, 2)]);

    $this->artisan('content:audit-step-by-step', ['--path' => $dir])
        ->expectsOutputToContain('stadium-q1: first: counted 2, more than 1')
        ->assertFailed();
});

it('exits 1 on a rule violation of a new-format file', function () {
    sacSync();
    $item = sacNewItem('stadium-q1', 1950, 1);
    $item['steps'][1]['keys'] = ['entity:Q1'];

    $this->artisan('content:audit-step-by-step', ['--path' => sacDir([$item])])
        ->expectsOutputToContain('stadium-q1: shared_key: steps 2 and 3 share entity:Q1')
        ->assertFailed();
});
