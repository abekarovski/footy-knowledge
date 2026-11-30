<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Duel;
use App\Models\User;
use App\Versus\DuelReferee;
use App\Versus\DuelState;
use App\Versus\VersusException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Local only (404 anywhere else, the servers run staging or production): fires a timer of a battle now instead of
 * waiting for it, so a browser test does not wait 2 minutes or 30 seconds. It sets the stored deadline to now and runs
 * the same code the queue job runs.
 */
class DevVersusController extends Controller
{
    public function expire(Request $request, Duel $duel, DuelReferee $referee): JsonResponse
    {
        abort_unless(app()->isLocal(), 404);

        /** @var User $user */
        $user = $request->user();
        if (! $duel->isPlayer($user->id)) {
            throw VersusException::forbidden();
        }
        $data = $request->validate([
            'timer' => ['required', 'string', Rule::in(['finish', 'away'])],
            'user_id' => ['nullable', 'integer', Rule::in([$duel->challenger_id, $duel->opponent_id])],
        ]);

        $duel->refresh();
        if ($data['timer'] === 'finish') {
            $this->fire($duel, 'finish_deadline_at');
            $referee->declareAtDeadline($duel->id);
        } else {
            $userId = $data['user_id'] ?? collect([$duel->challenger_id, (int) $duel->opponent_id])->first(fn (int $id) => $duel->awayUntil($id) !== null);
            if ($userId === null) {
                throw new VersusException('That timer is not set.', 409);
            }
            $this->fire($duel, $duel->side((int) $userId).'_away_until');
            $referee->forfeitIfAway($duel->id, (int) $userId);
        }

        $fresh = Duel::query()->with(['challenger', 'opponent'])->findOrFail($duel->id);

        return response()->json([...DuelState::for($fresh, $user->id), 'now' => now()->getTimestampMs()]);
    }

    /** Sets a stored deadline of a running battle to now; 409 when that timer is not set. */
    private function fire(Duel $duel, string $column): void
    {
        if (! $duel->isActive() || $duel->{$column} === null) {
            throw new VersusException('That timer is not set.', 409);
        }
        Duel::query()->whereKey($duel->id)->toBase()->update([$column => now()->startOfSecond()]);
    }
}
