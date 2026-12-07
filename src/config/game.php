<?php

// Scoring and timing: the original quiz's PTS constants, except Quickfire's right and wrong values (#137, the original:
// kzRight and kzWrong).
// Every game's round lasts `seconds` (#132) and a move up to `grace_seconds` after that still counts; the original has a
// clock in Longest Word only.
return [
    'points' => [
        'letter' => 2,
        'pair' => 2,
        'quickfire_right' => 3,
        'quickfire_wrong' => -1,
        'steps' => [20, 18, 16, 14, 12, 10, 8],
        'association_final' => 10,
        'association_per_column' => 5,
    ],

    'longest_word' => [
        'letters' => 12,
        'seed_min_length' => 7,
        'seed_max_length' => 10,
        // A board makes at least short_words_min seed or term words of short_min_length to short_max_length letters;
        // each seed word gets redraws_per_seed filler draws to reach it.
        'short_min_length' => 4,
        'short_max_length' => 5,
        'short_words_min' => 3,
        'redraws_per_seed' => 50,
        'vowel_chance' => 0.4,
        'vowels' => 'AEIOU',
        'consonants' => 'BCDFGHKLMNPRSTVZ',
        'reveal_ms' => 250,
        'seconds' => 60,
        // A submit that arrives this long after the clock ran out still counts (network latency).
        'grace_seconds' => 3,
    ],

    'connections' => [
        'pairs' => 8,
        'seconds' => 60,
        'grace_seconds' => 3,
    ],

    'quickfire' => [
        'questions' => 10,
        'seconds' => 60,
        'grace_seconds' => 3,
    ],

    // Step by Step draws a difficulty by these weights (1 easy, 2 medium, 3 hard), then a puzzle of it at random; a
    // level without a puzzle is left out of the draw.
    'steps' => [
        'mix' => [1 => 50, 2 => 35, 3 => 15],
        'seconds' => 60,
        'grace_seconds' => 3,
    ],

    'associations' => [
        'tried_shown' => 12,
        'seconds' => 60,
        'grace_seconds' => 3,
    ],
];
