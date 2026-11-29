<?php

namespace App\Enums;

/**
 * A nation's football confederation (nations.confederation), derived from Wikidata's P463 (member of) by
 * catalogue:fetch; the Wikidata items are CatalogueFetcher::CONFEDERATIONS.
 */
enum Confederation: string
{
    case Uefa = 'UEFA';
    case Conmebol = 'CONMEBOL';
    case Concacaf = 'CONCACAF';
    case Caf = 'CAF';
    case Afc = 'AFC';
    case Ofc = 'OFC';
}
