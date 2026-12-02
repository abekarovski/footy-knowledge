<?php

namespace App\Enums;

/**
 * How many independent sources agree on a fact (the `confirmation` columns): `confirmed` when two sources give the
 * same fact (the second one is in the `second_*` columns), `single` when only one gives it, `conflicting` when they
 * disagree (written with the primary source's values; never presented as confirmed).
 */
enum Confirmation: string
{
    case Confirmed = 'confirmed';
    case Single = 'single';
    case Conflicting = 'conflicting';
}
