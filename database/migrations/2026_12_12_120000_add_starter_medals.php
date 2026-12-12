<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The tiers of an Activity medal, Bronze to Diamond: the XP each gives. */
    private const array TIER_XP = [10, 25, 50, 100, 250];

    public function up(): void
    {
        // A medal with no condition is given by hand only (docs/architecture/engagement.md, "Medals").
        Schema::table('engagement_medals', function (Blueprint $table) {
            $table->json('condition')->nullable()->change();
        });

        // The brief's five collections and the medals it describes that the site can already count, as drafts: an
        // administrator reads each and switches it on (docs/admin/engagement.md, "Medals").
        $now = CarbonImmutable::now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];

        foreach (['welcome' => 'Welcome', 'loyalty' => 'Loyalty', 'activity' => 'Activity', 'expertise' => 'Expertise', 'special' => 'Special'] as $key => $name) {
            DB::table('engagement_collections')->insertOrIgnore(['key' => $key, 'name' => $name, 'position' => DB::table('engagement_collections')->count(), ...$stamp]);
        }

        $collections = DB::table('engagement_collections')->pluck('id', 'key');

        foreach (self::medals() as [$key, $collection, $name, $description, $type, $xp, $rows, $extra]) {
            if (DB::table('engagement_medals')->where('key', $key)->exists()) {
                continue;
            }

            $id = DB::table('engagement_medals')->insertGetId([
                'key' => $key,
                'collection_id' => $collections[$collection] ?? null,
                'name' => $name,
                'description' => $description,
                'type' => $type,
                'repeat' => null,
                'hidden' => $extra['hidden'] ?? false,
                'status' => 'draft',
                'condition' => $rows === null ? null : json_encode(['match' => $extra['match'] ?? 'all', 'rows' => $rows]),
                'xp' => $xp,
                ...$stamp,
            ]);

            foreach ($extra['tiers'] ?? [] as $index => $threshold) {
                DB::table('engagement_medal_tiers')->insert(['medal_id' => $id, 'position' => $index + 1, 'threshold' => $threshold, 'xp' => self::TIER_XP[$index], ...$stamp]);
            }
        }
    }

    public function down(): void
    {
        $keys = array_column(self::medals(), 0);
        // A starter medal someone was given stays, with its awards.
        $ids = DB::table('engagement_medals')->whereIn('key', $keys)->whereNotIn('id', DB::table('engagement_medal_awards')->distinct()->pluck('medal_id'))->pluck('id');
        DB::table('engagement_medal_tiers')->whereIn('medal_id', $ids)->delete();
        DB::table('engagement_medals')->whereIn('id', $ids)->delete();

        // A medal given by hand only has no condition to put back: while one is left, the column stays nullable.
        if (DB::table('engagement_medals')->whereNull('condition')->doesntExist()) {
            Schema::table('engagement_medals', function (Blueprint $table) {
                $table->json('condition')->nullable(false)->change();
            });
        }
    }

    /**
     * Key, collection, name, description, kind, XP, the condition's rows (null: given by hand), and what else.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: int, 6: list<array<string, mixed>>|null, 7: array<string, mixed>}>
     */
    private static function medals(): array
    {
        $first = fn (string $signal, array $filters = []): array => [['signal' => $signal, 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all'], ...($filters === [] ? [] : ['filters' => $filters])]];
        $count = fn (string $signal, string $count, int $value, array $more = []): array => [['signal' => $signal, 'count' => $count, 'op' => 'gte', 'value' => $value, 'period' => ['type' => 'all'], ...$more]];

        return [
            ['hello-guru', 'welcome', 'Hello, Guru!', 'Create your account.', 'once', 15, $first('account.registered'), []],
            ['verified-guru', 'welcome', 'Verified Guru', 'Confirm your email address.', 'once', 15, $first('account.email_confirmed'), []],
            ['identity', 'welcome', 'Identity Established', 'Add an avatar, a display name and a few words about yourself.', 'once', 15, $first('account.profile_completed'), []],
            ['first-impression', 'welcome', 'First Impression', 'Cast your first vote.', 'once', 15, $first('vote.cast'), []],
            ['first-words', 'welcome', 'First Words', 'Leave a comment that stays up after moderation.', 'once', 15, $first('comment.kept'), []],
            ['game-on', 'welcome', 'Game On', 'Finish your first game.', 'once', 15, $first('game.completed'), []],
            ['first-contribution', 'welcome', 'First Contribution', 'Get your first post published.', 'once', 15, $first('post.published'), []],
            ['the-initiation', 'welcome', 'The Initiation', 'Collect every Welcome medal.', 'once', 100, $count('medal.earned', 'count', 7, ['filters' => ['collection' => 'welcome']]), []],
            ['welcome-back', 'loyalty', 'Welcome Back', 'Come back and do something the next day.', 'once', 10, $count('day.active', 'streak', 2), []],
            ['getting-warm', 'loyalty', 'Getting Warm', 'Be active 3 days in a row.', 'once', 15, $count('day.active', 'streak', 3), []],
            ['weekly-guru', 'loyalty', 'Weekly Guru', 'Be active 7 days in a row.', 'once', 50, $count('day.active', 'streak', 7), []],
            ['true-believer', 'loyalty', 'True Believer', 'Be active 30 days in a row.', 'once', 150, $count('day.active', 'streak', 30), []],
            ['legendary-loyalty', 'loyalty', 'Legendary Loyalty', 'Be active 100 days in a row.', 'once', 500, $count('day.active', 'streak', 100), []],
            ['eternal-guru', 'loyalty', 'Eternal Guru', 'Be active 365 days in a row.', 'once', 1000, $count('day.active', 'streak', 365), ['hidden' => true]],
            ['voter', 'activity', 'The Voter', 'Cast {count} votes.', 'tiers', 0, $count('vote.cast', 'count', 10), ['tiers' => [10, 50, 250, 1000, 5000]]],
            ['commentator', 'activity', 'The Commentator', 'Leave {count} comments that stay up after moderation.', 'tiers', 0, $count('comment.kept', 'count', 5), ['tiers' => [5, 25, 100, 500, 1000]]],
            ['collector', 'activity', 'The Collector', 'Publish {count} posts that pass moderation.', 'tiers', 0, $count('post.published', 'count', 1), ['tiers' => [1, 5, 25, 100, 500]]],
            ['player', 'activity', 'The Player', 'Finish {count} games.', 'tiers', 0, $count('game.completed', 'count', 5), ['tiers' => [5, 25, 100, 500, 1000]]],
            ['regular', 'activity', 'The Regular', 'Be active on {count} days.', 'tiers', 0, $count('day.active', 'count', 5), ['tiers' => [5, 15, 30, 100, 365]]],
            ['influencer', 'activity', 'The Influencer', 'Get {count} votes on your posts.', 'tiers', 0, $count('my_post.voted', 'count', 10), ['tiers' => [10, 50, 250, 1000, 5000]]],
            ['sharp-eye', 'expertise', 'Sharp Eye', 'Finish a game without a single mistake.', 'once', 25, $first('game.perfect'), []],
            ['ai-detective', 'expertise', 'AI Detective', 'Answer right in at least 85% of 100 rounds that have a right answer.', 'once', 25, $count('round.answered', 'accuracy', 85, ['filters' => ['round_type' => 'objective'], 'sample' => 100]), []],
            ['crowd-reader', 'expertise', 'Crowd Reader', 'Match the crowd in 50 rounds.', 'once', 25, $count('round.answered', 'count', 50, ['filters' => ['round_type' => 'crowd', 'outcome' => 'right']]), []],
            ['against-crowd', 'expertise', 'Against the Crowd', 'Go against the crowd 10 times in one game.', 'once', 25, $count('round.answered', 'count', 10, ['filters' => ['round_type' => 'crowd', 'outcome' => 'wrong'], 'per_play' => true]), []],
            ['anniversary', 'special', 'Anniversary', 'A year since you joined.', 'once', 25, $count('account.anniversary', 'count', 1), []],
            // A return carries the longest of 14, 30 and 60 days it reached: 30 days away or more is either of two.
            ['comeback', 'special', 'The Comeback', 'Come back after 30 days away.', 'once', 25, [...$first('account.returned', ['days_away' => '30']), ...$first('account.returned', ['days_away' => '60'])], ['match' => 'any']],
            ['bug-hunter', 'special', 'Bug Hunter', 'Helped us find a bug.', 'once', 50, null, []],
        ];
    }
};
