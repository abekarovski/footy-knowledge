<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('duels', function (Blueprint $table) {
            // A duels row exists only once an invite is accepted (duel_invites holds the open and refused ones).
            $table->timestamp('started_at')->nullable()->after('winner_id');
            $table->timestamp('finish_deadline_at')->nullable()->after('started_at');
            $table->timestamp('finished_at')->nullable()->after('finish_deadline_at');
            $table->string('end_reason', 20)->nullable()->after('finished_at');
            $table->foreignId('forfeited_by')->nullable()->after('end_reason')->constrained('users');
            $table->timestamp('challenger_away_until')->nullable()->after('forfeited_by');
            $table->timestamp('opponent_away_until')->nullable()->after('challenger_away_until');
            $table->timestamp('challenger_seen_at')->nullable()->after('opponent_away_until');
            $table->timestamp('opponent_seen_at')->nullable()->after('challenger_seen_at');
            $table->index(['challenger_id', 'status']);
            $table->index(['opponent_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('duels', function (Blueprint $table) {
            $table->dropIndex(['challenger_id', 'status']);
            $table->dropIndex(['opponent_id', 'status']);
            $table->dropConstrainedForeignId('forfeited_by');
            $table->dropColumn([
                'started_at', 'finish_deadline_at', 'finished_at', 'end_reason',
                'challenger_away_until', 'opponent_away_until', 'challenger_seen_at', 'opponent_seen_at',
            ]);
        });
    }
};
