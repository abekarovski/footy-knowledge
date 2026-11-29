<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Http\Controllers\Controller;
use App\Http\Requests\Game\ReportRequest;
use App\Models\ContentReport;
use App\Models\Play;
use App\Models\Round;
use App\Models\RoundPuzzle;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * "Report a problem" on a round: stores a pending content_reports row and answers 204 with nothing else, so a
 * report never tells the player anything about the answer. Finished games take reports too.
 */
class ReportController extends Controller
{
    public function store(ReportRequest $request, Play $game): Response
    {
        // Another player's game is not found, the same as an unknown one.
        abort_unless(Gate::allows('view', $game), 404);

        $type = $request->game();
        $note = (string) $request->validated('note');
        $puzzleId = null;
        if ($type === Game::LongestWord) {
            $note = $request->word().': '.$note;
        } else {
            $round = Round::query()->where('round_set_id', $game->round_set_id)->where('game', $type)->firstOrFail();
            $puzzleId = RoundPuzzle::query()
                ->where('round_id', $round->id)
                ->where('position', $request->position())
                ->firstOrFail()
                ->puzzle_id;
        }

        ContentReport::query()->create([
            'user_id' => $game->user_id,
            'play_id' => $game->id,
            'game' => $type,
            'puzzle_id' => $puzzleId,
            'target' => (string) $request->validated('target'),
            'note' => $note,
        ]);

        return response()->noContent();
    }
}
