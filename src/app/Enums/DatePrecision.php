<?php

namespace App\Enums;

/**
 * How much of a date its source knows (the `<x>_precision` columns): the day, the month or only the year. The
 * `<x>_on` DATE column is set at day precision only; a year-precision date is never widened to a day.
 */
enum DatePrecision: string
{
    case Day = 'day';
    case Month = 'month';
    case Year = 'year';
}
