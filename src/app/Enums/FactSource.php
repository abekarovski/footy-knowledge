<?php

namespace App\Enums;

/**
 * Where an imported fact comes from (the `source` columns). The cases are the CC0 sources the catalogue may import
 * from; the importer allowlist has the same keys.
 */
enum FactSource: string
{
    case Wikidata = 'wikidata';
    case Openfootball = 'openfootball';
    case Martj42 = 'martj42';
}
