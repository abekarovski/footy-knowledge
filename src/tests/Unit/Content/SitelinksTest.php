<?php

use App\Content\Generation\Sitelinks;

// The reader of a catalogue snapshot's sitelinks.jsonl, shared by the Quickfire and the Step by Step generator.

/** A directory with $content as its sitelinks.jsonl; without it, with none. */
function sitelinksDir(?string $content): string
{
    $dir = sys_get_temp_dir().'/footy-sitelinks-'.bin2hex(random_bytes(6));
    mkdir($dir);
    if ($content !== null) {
        file_put_contents("$dir/sitelinks.jsonl", $content);
    }

    return $dir;
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/footy-sitelinks-*') ?: [] as $dir) {
        array_map(unlink(...), glob("$dir/*") ?: []);
        rmdir($dir);
    }
});

it('reads the counts of sitelinks.jsonl by QID, 0 for a QID without a line', function () {
    $sitelinks = Sitelinks::read(sitelinksDir('{"qid":"Q16","sitelinks":398}'."\n".'{"qid":"Q18","sitelinks":0}'."\n".'{"qid":"Q155","sitelinks":60}'."\n"));

    expect($sitelinks->of('Q16'))->toBe(398)
        ->and($sitelinks->of('Q155'))->toBe(60)
        ->and($sitelinks->of('Q18'))->toBe(0)
        ->and($sitelinks->of('Q1'))->toBe(0)
        ->and($sitelinks->of(null))->toBe(0)
        ->and($sitelinks->all())->toBe(['Q16' => 398, 'Q18' => 0, 'Q155' => 60]);
});

it('lists the QIDs with at least a count', function () {
    $sitelinks = Sitelinks::read(sitelinksDir('{"qid":"Q16","sitelinks":398}'."\n".'{"qid":"Q18","sitelinks":59}'."\n".'{"qid":"Q155","sitelinks":60}'."\n"));

    expect($sitelinks->atLeast(60))->toBe(['Q16', 'Q155'])
        ->and($sitelinks->atLeast(399))->toBe([]);
});

it('holds no count for a directory without sitelinks.jsonl', function () {
    $sitelinks = Sitelinks::read(sitelinksDir(null));

    expect($sitelinks->all())->toBe([])
        ->and($sitelinks->atLeast(1))->toBe([]);
});
