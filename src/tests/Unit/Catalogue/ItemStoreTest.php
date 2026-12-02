<?php

use App\Catalogue\Fetch\ItemStore;

function storedEntity(string $qid, string $label = 'Name'): array
{
    return ['id' => $qid, 'lastrevid' => 100 + (int) mb_substr($qid, 1), 'labels' => ['en' => ['language' => 'en', 'value' => $label]],
        'aliases' => [], 'claims' => ['P54' => [['mainsnak' => ['snaktype' => 'value', 'datavalue' => ['value' => ['id' => 'Q9']]], 'rank' => 'normal', 'id' => "{$qid}\$x"]]]];
}

it('gives back what was stored, as an array like the entity it was made from', function () {
    $store = new ItemStore;
    $store->set('Q1', storedEntity('Q1', 'Zoë Ünal'));
    $store->set('Q2', null);

    expect($store->get('Q1'))->toBe(storedEntity('Q1', 'Zoë Ünal'))
        ->and($store['Q1']['labels']['en']['value'])->toBe('Zoë Ünal')
        ->and($store['Q1']['claims']['P54'][0]['id'])->toBe('Q1$x');
});

it('tells an item Wikidata did not return from one that was never asked for', function () {
    $store = new ItemStore;
    $store->set('Q2', null);

    expect($store->has('Q2'))->toBeTrue()
        ->and($store->get('Q2'))->toBeNull()
        ->and(isset($store['Q2']))->toBeFalse()
        ->and($store['Q2'] ?? 'none')->toBe('none')
        ->and($store->has('Q3'))->toBeFalse()
        ->and($store->get('Q3'))->toBeNull()
        ->and($store['Q3']['id'] ?? 'none')->toBe('none');
});

it('reads an item after another one and after it was stored again', function () {
    $store = new ItemStore;
    $store->set('Q1', storedEntity('Q1', 'First'));
    $store->set('Q2', storedEntity('Q2', 'Second'));

    expect($store->get('Q1')['labels']['en']['value'])->toBe('First')
        ->and($store->get('Q2')['labels']['en']['value'])->toBe('Second')
        ->and($store->get('Q1')['labels']['en']['value'])->toBe('First');

    $store->set('Q1', storedEntity('Q1', 'Renamed'));

    expect($store->get('Q1')['labels']['en']['value'])->toBe('Renamed');
});

it('lists its items in the order stored, with the revision of each', function () {
    $store = new ItemStore;
    $store->set('Q30', storedEntity('Q30'));
    $store->set('Q4', null);
    $store->set('Q5', storedEntity('Q5'));

    expect($store->qids())->toBe(['Q30', 'Q4', 'Q5'])
        ->and($store->count())->toBe(3)
        ->and($store->revisions())->toBe(['Q30' => 130, 'Q4' => null, 'Q5' => 105])
        ->and(array_keys(iterator_to_array($store)))->toBe(['Q30', 'Q4', 'Q5']);
});

it('is read only through set()', function () {
    $store = new ItemStore;

    expect(function () use ($store) {
        $store['Q1'] = [];
    })->toThrow(LogicException::class)
        ->and(function () use ($store) {
            unset($store['Q1']);
        })->toThrow(LogicException::class);
});

it('keeps an item at a fraction of the memory of the array', function () {
    // A footballer as the fetch trims it: 8 P54 statements with their qualifiers, like the 647 recorded items it
    // measured on 2026-12-02 (1.1 MB as JSON, 15.4 MB as arrays, 0.4 MB compressed).
    $entity = storedEntity('Q1');
    for ($i = 0; $i < 8; $i++) {
        $entity['claims']['P54'][$i] = ['mainsnak' => ['snaktype' => 'value', 'datavalue' => ['value' => ['id' => 'Q'.(1000 + $i)]]], 'rank' => 'normal',
            'id' => 'Q1$'.bin2hex(random_bytes(16)), 'qualifiers' => ['P580' => [['snaktype' => 'value', 'datavalue' => ['value' => ['time' => '+2001-01-01T00:00:00Z', 'precision' => 11]]]],
                'P1350' => [['snaktype' => 'value', 'datavalue' => ['value' => ['amount' => '+'.($i * 7)]]]]]];
    }
    $store = new ItemStore;
    gc_collect_cycles();
    $start = memory_get_usage();
    for ($i = 0; $i < 200; $i++) {
        $store->set("Q{$i}", $entity);
    }
    $stored = memory_get_usage() - $start;
    $copy = [];
    $start = memory_get_usage();
    for ($i = 0; $i < 200; $i++) {
        $copy[$i] = json_decode(json_encode($entity), true);
    }
    $arrays = memory_get_usage() - $start;

    expect($stored * 5)->toBeLessThan($arrays);
});
