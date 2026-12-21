<?php

namespace App\Enums;

/**
 * Everything Engagement can count (docs/architecture/engagement.md, "Signals"):
 * a kind of thing a member does, or that happens to them, that the site
 * records as a fact in `engagement_facts` (RecordEngagementFactAction). XP,
 * medals, quests and streaks never look at votes or games themselves, only at
 * these facts, so an administrator builds a rule from signals without a
 * release, and a new kind of action needs a developer once: a signal here and
 * the line that records it.
 *
 * Each signal says the part of the site it comes from, the ways a condition
 * may count it, the details its facts carry to filter by, whether a guest's
 * browser can have it before there is an account, and whether the site
 * records it yet. The value is the key a fact and a condition store: never
 * renamed once facts carry it.
 */
enum EngagementSignal: string
{
    case AccountRegistered = 'account.registered';
    case AccountEmailConfirmed = 'account.email_confirmed';
    case AccountProfileCompleted = 'account.profile_completed';
    case AccountSocialLinked = 'account.social_linked';
    case AccountAnniversary = 'account.anniversary';
    case AccountReturned = 'account.returned';
    case SiteOpened = 'site.opened';

    case VoteCast = 'vote.cast';
    case RatingAnswered = 'rating.answered';
    case CommentKept = 'comment.kept';
    case CommentReplied = 'comment.replied';
    case CommentPosted = 'comment.posted';
    case PostPublished = 'post.published';
    case PostSubmitted = 'post.submitted';
    case PostSaved = 'post.saved';
    case AuthorFollowed = 'author.followed';
    case ReportUpheld = 'report.upheld';

    case MyPostVoted = 'my_post.voted';
    case MyCommentUpvoted = 'my_comment.upvoted';
    case MyCommentReplied = 'my_comment.replied';
    case FollowerGained = 'follower.gained';
    case MyPostHot = 'my_post.hot';
    case MyPostInGame = 'my_post.in_game';

    case GameStarted = 'game.started';
    case GameCompleted = 'game.completed';
    case GamePerfect = 'game.perfect';
    case RoundAnswered = 'round.answered';
    case GamePoints = 'game.points';
    case GameResultShared = 'game.result_shared';

    case DuelWon = 'duel.won';
    case DuelLost = 'duel.lost';
    case DuelLadderCompleted = 'duel.ladder_completed';
    case DuelSent = 'duel.sent';
    case DuelAccepted = 'duel.accepted';

    case InviteRegistered = 'invite.registered';
    case InviteActivated = 'invite.activated';

    case DayActive = 'day.active';
    case LevelReached = 'level.reached';
    case MedalEarned = 'medal.earned';
    case StreakDay = 'streak.day';
    case DayFrozen = 'day.frozen';
    case QuestCompleted = 'quest.completed';
    case ChallengeCompleted = 'challenge.completed';
    case BoardPlaced = 'board.placed';
    case BoardTop = 'board.top';

    public function group(): EngagementSignalGroup
    {
        return match ($this) {
            self::AccountRegistered, self::AccountEmailConfirmed, self::AccountProfileCompleted, self::AccountSocialLinked,
            self::AccountAnniversary, self::AccountReturned, self::SiteOpened => EngagementSignalGroup::Account,
            self::VoteCast, self::RatingAnswered, self::CommentKept, self::CommentReplied, self::CommentPosted, self::PostPublished,
            self::PostSubmitted, self::PostSaved, self::AuthorFollowed, self::ReportUpheld => EngagementSignalGroup::Content,
            self::MyPostVoted, self::MyCommentUpvoted, self::MyCommentReplied, self::FollowerGained, self::MyPostHot,
            self::MyPostInGame => EngagementSignalGroup::Recognition,
            self::GameStarted, self::GameCompleted, self::GamePerfect, self::RoundAnswered, self::GamePoints,
            self::GameResultShared => EngagementSignalGroup::Games,
            self::DuelWon, self::DuelLost, self::DuelLadderCompleted, self::DuelSent, self::DuelAccepted => EngagementSignalGroup::Duels,
            self::InviteRegistered, self::InviteActivated => EngagementSignalGroup::Invites,
            self::DayActive, self::LevelReached, self::MedalEarned, self::StreakDay, self::DayFrozen, self::QuestCompleted, self::ChallengeCompleted, self::BoardPlaced, self::BoardTop => EngagementSignalGroup::Engine,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::AccountRegistered => 'Signed up',
            self::AccountEmailConfirmed => 'Email confirmed',
            self::AccountProfileCompleted => 'Profile completed',
            self::AccountSocialLinked => 'Google or Facebook linked',
            self::AccountAnniversary => 'Sign-up anniversary',
            self::AccountReturned => 'Came back after days away',
            self::SiteOpened => 'Opened the site',
            self::VoteCast => 'Voted on a post',
            self::RatingAnswered => 'Answered a rating question',
            self::CommentKept => 'Comment kept after moderation (48 h)',
            self::CommentReplied => 'Replied to a comment',
            self::PostPublished => 'Post published',
            self::PostSaved => 'Saved a post',
            self::AuthorFollowed => 'Followed an author',
            self::ReportUpheld => 'Report upheld by a moderator',
            self::MyPostVoted => 'Vote on my post',
            self::MyCommentUpvoted => 'Upvote on my comment',
            self::MyCommentReplied => 'Reply to my comment',
            self::FollowerGained => 'New follower',
            self::MyPostHot => 'My post reached Hot',
            self::MyPostInGame => 'My post’s picture used in a game',
            self::GameStarted => 'Game started',
            self::GameCompleted => 'Game completed',
            self::GamePerfect => 'Perfect game',
            self::RoundAnswered => 'Round answered',
            self::GamePoints => 'Game points',
            self::GameResultShared => 'Shared a game result',
            self::DuelWon => 'Duel won',
            self::DuelLost => 'Duel lost',
            self::DuelLadderCompleted => 'Duel ladder completed',
            self::DuelSent => 'Duel challenge sent to a friend',
            self::DuelAccepted => 'Duel challenge from a friend accepted',
            self::InviteRegistered => 'Invited friend signed up',
            self::InviteActivated => 'Invited friend activated',
            self::DayActive => 'Active day',
            self::LevelReached => 'Level reached',
            self::MedalEarned => 'Medal earned',
            self::CommentPosted => 'Comment posted',
            self::PostSubmitted => 'Post sent',
            self::StreakDay => 'Streak day',
            self::DayFrozen => 'Day frozen',
            self::QuestCompleted => 'Quest completed',
            self::ChallengeCompleted => 'Challenge completed',
            self::BoardPlaced => 'Placed on a leaderboard',
            self::BoardTop => 'Top places on a leaderboard',
        };
    }

    /** What one fact of the signal is, in a sentence, for the reference list. */
    public function description(): string
    {
        return match ($this) {
            self::AccountRegistered => 'Created an account.',
            self::AccountEmailConfirmed => 'Opened the link in the confirmation email.',
            self::AccountProfileCompleted => 'Has an avatar, a display name and a few words about themselves.',
            self::AccountSocialLinked => 'Linked a Google or Facebook account.',
            self::AccountAnniversary => 'A year since signing up, every year.',
            self::AccountReturned => 'Did something after the days away the filter names.',
            self::SiteOpened => 'Opened a page of the site, once a day. Easy to do without taking part, so better kept out of rewards.',
            self::VoteCast => 'A vote on someone else’s post, once a post: taken back and cast again, it is still one.',
            self::RatingAnswered => 'An answer to a rating question on a post, once a question.',
            self::CommentKept => 'A comment still up 48 hours after it was posted, so moderation has had its say.',
            self::CommentReplied => 'A reply to someone’s comment.',
            self::PostPublished => 'The member’s own post went live in the feed.',
            self::PostSaved => 'Saved a post to come back to.',
            self::AuthorFollowed => 'Followed someone.',
            self::ReportUpheld => 'A report the member sent that a moderator agreed with.',
            self::MyPostVoted => 'Someone voted on the member’s post.',
            self::MyCommentUpvoted => 'Someone upvoted the member’s comment.',
            self::MyCommentReplied => 'Someone replied to the member’s comment.',
            self::FollowerGained => 'Someone followed the member.',
            self::MyPostHot => 'The member’s post reached Hot, the first time.',
            self::MyPostInGame => 'A picture from the member’s post went into a game.',
            self::GameStarted => 'Opened the first round of a game.',
            self::GameCompleted => 'Played a game through to its result; its value is the score as a share of the best possible, 0 to 100.',
            self::GamePerfect => 'Finished a game with every round right.',
            self::RoundAnswered => 'Answered one round of a game; the outcome says how it went.',
            self::GamePoints => 'The points a finished game gave.',
            self::GameResultShared => 'Shared the result of a game.',
            self::DuelWon => 'Won a duel in a game.',
            self::DuelLost => 'Lost a duel, every round played.',
            self::DuelLadderCompleted => 'Beat every opponent of a game’s duel ladder.',
            self::DuelSent => 'Challenged a friend to a duel.',
            self::DuelAccepted => 'Took up a friend’s duel challenge.',
            self::InviteRegistered => 'A friend the member invited created an account.',
            self::InviteActivated => 'A friend the member invited came back and took part.',
            self::DayActive => 'The first counted action of the member’s day, in their own time zone.',
            self::LevelReached => 'Reached a level of the site, once a level; its value is the level.',
            self::MedalEarned => 'Earned a medal, a tier of one, or a week or month of a repeated one; its value is the medal’s XP.',
            self::CommentPosted => 'Posted a comment or a reply, once a comment, whatever becomes of it.',
            self::PostSubmitted => 'Sent a post, published at once or for moderation, once a post.',
            self::StreakDay => 'A day of the member’s streak: one an action the streak counts was done on, or one a freeze kept.',
            self::DayFrozen => 'A day a freeze kept the member’s streak over, once a day.',
            self::QuestCompleted => 'Did every task of a quest, once a quest’s day, week or season — a personal one once; its value is the quest’s XP.',
            self::ChallengeCompleted => 'Did every task of a challenge they joined, in its days — once a challenge; its value is the challenge’s XP.',
            self::BoardPlaced => 'Placed on a leaderboard when its period closed, once a period; its value is the place.',
            self::BoardTop => 'Within the first places of a leaderboard when its period closed — 1st, top 3, top 10, top 100 — once each a period.',
        };
    }

    /**
     * The ways a condition may count it, the first the usual one.
     *
     * @return non-empty-list<EngagementCount>
     */
    public function counts(): array
    {
        return match ($this) {
            self::AccountRegistered, self::AccountEmailConfirmed, self::AccountProfileCompleted => [EngagementCount::First],
            self::AccountSocialLinked, self::AccountReturned => [EngagementCount::First, EngagementCount::Count],
            self::SiteOpened => [EngagementCount::Count, EngagementCount::DistinctDays, EngagementCount::Streak, EngagementCount::First],
            self::VoteCast => [EngagementCount::Count, EngagementCount::DistinctDays, EngagementCount::DistinctPosts, EngagementCount::DistinctCategories, EngagementCount::First],
            self::RatingAnswered => [EngagementCount::Count, EngagementCount::DistinctPosts, EngagementCount::First],
            self::CommentKept => [EngagementCount::Count, EngagementCount::DistinctDays, EngagementCount::First],
            self::PostPublished => [EngagementCount::Count, EngagementCount::DistinctCategories, EngagementCount::First],
            self::GameStarted, self::GameCompleted => [EngagementCount::Count, EngagementCount::DistinctGames, EngagementCount::DistinctDays, EngagementCount::First],
            self::RoundAnswered => [EngagementCount::Count, EngagementCount::Accuracy],
            self::GamePoints => [EngagementCount::Sum, EngagementCount::Best],
            self::DuelWon => [EngagementCount::Count, EngagementCount::Streak, EngagementCount::First],
            self::DayActive => [EngagementCount::Count, EngagementCount::Streak, EngagementCount::First],
            self::LevelReached => [EngagementCount::Best, EngagementCount::First],
            self::MedalEarned => [EngagementCount::Count, EngagementCount::First],
            self::CommentPosted, self::PostSubmitted => [EngagementCount::Count, EngagementCount::DistinctDays, EngagementCount::First],
            self::StreakDay => [EngagementCount::Count, EngagementCount::Streak, EngagementCount::First],
            self::DayFrozen => [EngagementCount::Count, EngagementCount::First],
            self::QuestCompleted => [EngagementCount::Count, EngagementCount::DistinctDays, EngagementCount::First],
            self::ChallengeCompleted => [EngagementCount::Count, EngagementCount::First],
            self::BoardPlaced, self::BoardTop => [EngagementCount::Count, EngagementCount::First],
            self::AccountAnniversary, self::MyPostVoted, self::MyCommentUpvoted, self::MyCommentReplied, self::FollowerGained,
            self::DuelLost => [EngagementCount::Count],
            self::CommentReplied, self::PostSaved, self::AuthorFollowed, self::ReportUpheld, self::MyPostHot, self::MyPostInGame,
            self::GamePerfect, self::GameResultShared, self::DuelLadderCompleted, self::DuelSent, self::DuelAccepted,
            self::InviteRegistered, self::InviteActivated => [EngagementCount::Count, EngagementCount::First],
        };
    }

    /**
     * The details its facts carry, so a condition can count only some of them.
     *
     * @return list<EngagementFilter>
     */
    public function filters(): array
    {
        return match ($this) {
            self::AccountReturned => [EngagementFilter::DaysAway],
            self::VoteCast, self::RatingAnswered, self::CommentKept, self::PostPublished, self::PostSubmitted, self::MyPostVoted,
            self::MyPostHot => [EngagementFilter::Category],
            self::RoundAnswered => [EngagementFilter::Game, EngagementFilter::RoundType, EngagementFilter::Outcome, EngagementFilter::Tag],
            self::MyPostInGame, self::GameStarted, self::GameCompleted, self::GamePerfect, self::GamePoints, self::GameResultShared,
            self::DuelWon, self::DuelLost, self::DuelLadderCompleted, self::DuelSent, self::DuelAccepted => [EngagementFilter::Game],
            self::MedalEarned => [EngagementFilter::Collection],
            self::BoardPlaced => [EngagementFilter::Board],
            self::BoardTop => [EngagementFilter::Board, EngagementFilter::Top],
            default => [],
        };
    }

    /**
     * Whether a guest's browser can have it before there is an account: playing a game and its duels. The facts
     * wait under the browser and become the account's when it signs up or in from there.
     */
    /** Whether it can be counted within one play at a time: a game's or a duel's, which carry the play. */
    public function countsPerPlay(): bool
    {
        return in_array($this->group(), [EngagementSignalGroup::Games, EngagementSignalGroup::Duels], true);
    }

    public function guestsToo(): bool
    {
        return in_array($this->group(), [EngagementSignalGroup::Games, EngagementSignalGroup::Duels], true);
    }

    /**
     * Whether the site records it yet: the actions that record each are in App\Support\Engagement\SiteFacts. The
     * match names every signal, so a new one needs an arm: `EngagementSignalStatus::NotYetRecorded` of its own until
     * its action writes it.
     */
    public function status(): EngagementSignalStatus
    {
        return match ($this) {
            self::AccountRegistered, self::AccountEmailConfirmed, self::AccountSocialLinked, self::AccountProfileCompleted,
            self::AccountAnniversary, self::AccountReturned, self::CommentKept, self::MyPostHot, self::MyPostInGame,
            self::VoteCast, self::RatingAnswered, self::CommentReplied, self::PostPublished, self::PostSaved,
            self::AuthorFollowed, self::ReportUpheld,
            self::MyPostVoted, self::MyCommentUpvoted, self::MyCommentReplied, self::FollowerGained,
            self::SiteOpened, self::GameStarted, self::GameCompleted, self::GamePerfect, self::RoundAnswered,
            self::GamePoints, self::GameResultShared, self::DuelWon, self::DuelLost, self::DuelLadderCompleted,
            self::DayActive, self::LevelReached, self::MedalEarned, self::CommentPosted, self::PostSubmitted, self::StreakDay,
            self::DayFrozen, self::QuestCompleted, self::ChallengeCompleted, self::BoardPlaced, self::BoardTop => EngagementSignalStatus::Recorded,
            self::DuelSent, self::DuelAccepted => EngagementSignalStatus::WithFriendDuels,
            self::InviteRegistered, self::InviteActivated => EngagementSignalStatus::WithReferrals,
        };
    }
}
