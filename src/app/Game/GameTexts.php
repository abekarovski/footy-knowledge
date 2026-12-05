<?php

namespace App\Game;

/**
 * The titles and descriptions of the five games by API key, in play order. Their one source is
 * resources/js/games.json, which GAMES in resources/js/stores/game.ts reads too.
 */
final class GameTexts
{
    /** @var array<string, array{title: string, description: string}>|null */
    private static ?array $games = null;

    /** @return array<string, array{title: string, description: string}> */
    public static function all(): array
    {
        return self::$games ??= self::read();
    }

    /** @return array{title: string, description: string}|null the texts of the game with this API key */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** @return array<string, array{title: string, description: string}> */
    private static function read(): array
    {
        /** @var list<array{key: string, title: string, description: string}> $list */
        $list = json_decode((string) file_get_contents(resource_path('js/games.json')), true, flags: JSON_THROW_ON_ERROR);

        $games = [];
        foreach ($list as $game) {
            $games[$game['key']] = ['title' => $game['title'], 'description' => $game['description']];
        }

        return $games;
    }
}
