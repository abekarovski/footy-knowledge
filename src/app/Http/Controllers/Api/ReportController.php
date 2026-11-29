<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\LongestWordRound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Game\ReportRequest;
use App\Models\ContentReport;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\Round;
use App\Models\RoundPuzzle;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Report a problem" on a round: stores a pending content_reports row and answers 204 with nothing else, so a
 * report never tells the player anything about the answer. Finished games take reports too. A Longest Word report
 * names word:- or a word on the player's screen (LongestWordRound::wordsOnScreen()); any other word is refused
 * with the same 422 as a target in the wrong format, so the computer's word before its reveal answers exactly like
 * a word that was never shown.
 */
class ReportController extends Controller
{
    public function store(ReportRequest $request, Play $game, LongestWordRound $longestWord): Response
    {
        // Another player's game is not found, the same as an unknown one, whatever the report names.
        abort_unless(Gate::allows('view', $game), 404);

        $type = $request->game();
        $round = Round::query()->where('round_set_id', $game->round_set_id)->where('game', $type)->firstOrFail();
        $note = (string) $request->validated('note');
        $puzzleId = null;
        if ($type === Game::LongestWord) {
            $word = $request->word();
            if ($word !== '-') {
                $playRound = PlayRound::query()->where('play_id', $game->id)->where('round_id', $round->id)->firstOrFail();
                $playRound->setRelation('round', $round);
                if (! in_array($word, $longestWord->wordsOnScreen($playRound), true)) {
                    throw ValidationException::withMessages(['target' => ReportRequest::DOES_NOT_FIT]);
                }
            }
            $note = $word.': '.$note;
        } else {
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
