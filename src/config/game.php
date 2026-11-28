<?php

// Scoring and timing of the original quiz (its PTS constants).
return [
    'points' => [
        'letter' => 2,
        'pair' => 2,
        'quickfire_right' => 10,
        'quickfire_wrong' => -5,
        'steps' => [20, 18, 16, 14, 12, 10, 8],
        'association_final' => 10,
        'association_per_column' => 5,
    ],

    'longest_word' => [
        'letters' => 12,
        'seed_min_length' => 7,
        'seed_max_length' => 10,
        'vowel_chance' => 0.4,
        'vowels' => 'AEIOU',
        'consonants' => 'BCDFGHKLMNPRSTVZ',
        'reveal_ms' => 250,
        'seconds' => 60,
        // A submit that arrives this long after the clock ran out still counts (network latency).
        'grace_seconds' => 3,
    ],

    'connections' => [
        'pairs' => 10,
    ],

    'quickfire' => [
        'questions' => 10,
    ],

    'associations' => [
        'tried_shown' => 12,
    ],
];
