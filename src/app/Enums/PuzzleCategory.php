<?php

namespace App\Enums;

use LogicException;

/**
 * What a Connections puzzle asks to match (puzzles.category; null on other games and on a puzzle without one). Puzzle
 * metadata: it never serialises, the board shows only the title.
 */
enum PuzzleCategory: string
{
    case ClubStadium = 'club_stadium';
    case ClubCity = 'club_city';
    case ClubFounded = 'club_founded';
    case PlayerNationalTeam = 'player_national_team';
    case PlayerClub = 'player_club';
    case WinnerYear = 'winner_year';

    /**
     * The board's title. A winners puzzle names its competition, and asks for the year of a competition of national
     * teams ($international) or the season of one of clubs; the other categories ignore both arguments.
     *
     * @throws LogicException a winners title without a competition
     */
    public function title(?string $competition = null, bool $international = false): string
    {
        return match ($this) {
            self::ClubStadium => 'Match the stadium to its club',
            self::ClubCity => 'Match the club to its city',
            self::ClubFounded => 'Match the club to the year it was founded',
            self::PlayerNationalTeam => 'Match the player to his country',
            self::PlayerClub => 'Match the player to his current club',
            self::WinnerYear => sprintf(
                'Match the %s winner to the %s',
                $competition ?? throw new LogicException('A winners title needs a competition.'),
                $international ? 'year' : 'season',
            ),
        };
    }
}
