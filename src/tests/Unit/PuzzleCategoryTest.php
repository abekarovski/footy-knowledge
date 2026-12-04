<?php

use App\Enums\PuzzleCategory;

it('has the six generator categories', function () {
    expect(array_column(PuzzleCategory::cases(), 'value'))->toBe([
        'club_stadium', 'club_city', 'club_founded', 'player_national_team', 'player_club', 'winner_year',
    ]);
});

it('titles the board of a category', function (PuzzleCategory $category, string $title) {
    expect($category->title())->toBe($title);
})->with([
    [PuzzleCategory::ClubStadium, 'Match the stadium to its club'],
    [PuzzleCategory::ClubCity, 'Match the club to its city'],
    [PuzzleCategory::ClubFounded, 'Match the club to the year it was founded'],
    [PuzzleCategory::PlayerNationalTeam, 'Match the player to his country'],
    [PuzzleCategory::PlayerClub, 'Match the player to his current club'],
]);

it('names the competition of a winners puzzle, by season for clubs and by year for national teams', function () {
    expect(PuzzleCategory::WinnerYear->title('Champions League'))->toBe('Match the Champions League winner to the season')
        ->and(PuzzleCategory::WinnerYear->title('World Cup', true))->toBe('Match the World Cup winner to the year');
});

it('has no winners title without a competition', function () {
    expect(fn () => PuzzleCategory::WinnerYear->title())->toThrow(LogicException::class);
});
