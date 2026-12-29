<?php

use App\Console\Commands\AnalyticsWarmFiguresCommand;
use App\Console\Commands\MediaBackfillVariantsCommand;
use App\Console\Commands\MediaRecordChecksumsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Content Studio's dispatcher (docs/architecture/studio-plans.md, "Running a
// plan"): sends the approved plans' actions that are due and sends again
// those lost on their way. The schedule and the recovery: an approval, a run
// done with actions waiting for it, a Retry or a Resume and switching the
// executor on wake the same dispatcher at once (StudioDispatchWake), so a
// plan never waits a minute between generations. Off until the project's
// content_studio_execution_enabled flag is switched on: until then every
// run is a no-op that sends and changes nothing. Its overlap lock lasts five
// minutes, not the default day: a scheduler killed in the middle of a run
// would otherwise stop every send for a day. A run takes seconds, and two
// runs at once never send one action twice, so a lock that lapses early
// costs nothing.
// Declared before the day's purges and the hour's hot sweep, which run in
// the scheduler's own process one after another: a minute's sends start
// before them, not after.
Schedule::command('studio:dispatch-due')->everyMinute()->withoutOverlapping(5);

// Non-orphan mode only, never --force: eligibility itself (grace-expired +
// unreferenced, re-verified under lock by MediaLifecycleService::purge())
// is the safety gate for this default mode — see docs/architecture/media.md.
// Physical-orphan deletion stays a manual, explicit `--orphans --force`
// operation and is never scheduled.
Schedule::command('media:purge')->daily()->withoutOverlapping();

// The files of erased pictures and videos that would not go when they were erased.
Schedule::command('media:finish-erasures')->hourlyAt(15)->withoutOverlapping(30);

// What video processing leaves behind: originals past their retention, the
// files of failed uploads, and uploads whose job was lost.
Schedule::command('media:sweep-videos')->hourly()->withoutOverlapping();

// The pictures of posts whose removal was finalised that are still on the
// public disk — finalised before pictures were taken off at once, or whose
// move failed (docs/architecture/media.md, "Withdrawn pictures").
Schedule::command('media:withdraw-removed')->dailyAt('04:40')->withoutOverlapping();

// The variants older pictures miss — one added to the registry since they
// were uploaded, or their AVIF copies once the host's GD can write AVIF
// (docs/architecture/media.md, "Backfilling new variants"): at most 50
// pictures a run, none started after four minutes, at a lower CPU priority
// than the site, so a shared host gains them over days without a spike.
// Every ten minutes, staging's runs five minutes after production's on the
// host they share. A run goes to the background, and its overlap lock lasts
// half an hour: a scheduler killed mid-run holds the next runs back for no
// longer than that.
Schedule::command('media:backfill-variants')->cron(MediaBackfillVariantsCommand::cron((string) app()->environment()))->withoutOverlapping(30)->runInBackground();

// The fingerprints of files stored before they were recorded (docs/architecture/media.md, "Fingerprints"): all of
// them within a run or two, and from then on a run that finds nothing to do. In the background, for as long as it
// reads: the scheduler's own process has the minute's other commands to start.
Schedule::command('media:record-checksums')->dailyAt(MediaRecordChecksumsCommand::at((string) app()->environment()))->withoutOverlapping(30)->runInBackground();

// A whole copy of the site's media at every connected store beside its own (docs/architecture/media.md, "Copies"):
// what was stored since the last time every five minutes, the whole of it once a night. Nothing on a site that keeps
// its media on this server under the server's own names.
Schedule::command('media:mirror')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground();
Schedule::command('media:mirror --whole --seconds=1500')->dailyAt('04:50')->withoutOverlapping(120)->runInBackground();

// Whether yt-dlp still takes videos from each site it may import from; a site
// broken two days running is reported.
Schedule::command('import:check-ytdlp-sites')->dailyAt('04:20')->withoutOverlapping(30)->runInBackground();

// The stored totals of posts' rating answers, which the cards read in place of
// counting the votes (docs/rating/configurable-voting.md, "Stored totals"):
// every write of an answer writes them again, so this hourly comparison with
// the votes finds nothing — except the answers a release from before them took:
// the one still serving while a deploy filled them, or one rolled back to. Within
// the hour those cards show their answers again. A total that differs is written
// again under its post's lock, the one every answer takes, and logged. It reads
// every vote once, so it goes to the background; its overlap lock lasts an hour.
Schedule::command('ratings:rebuild-totals')->hourlyAt(10)->withoutOverlapping(60)->runInBackground();

// Retention purge for author-deleted posts (docs/architecture/
// post-lifecycle.md): eligibility is re-verified per post under lock by
// PostRetentionPurgeService, so the schedule itself carries no policy.
Schedule::command('posts:purge')->daily()->withoutOverlapping();

// Author-deleted leaf comments (docs/architecture/comment-lifecycle.md):
// enabled by default with the 21-day comment retention; structural,
// parent-post, moderation and report holds are re-verified per comment
// under lock. Bad config makes the run fail closed without purging.
Schedule::command('comments:purge-deleted')->daily()->withoutOverlapping();

// Finalized moderation removals (docs/architecture/
// moderation-content-lifecycle.md): disabled by default — with empty
// MODERATION_CONTENT_RETENTION_DAYS this is a cheap safe no-op, and
// setting the variable later enables the same schedule unchanged.
Schedule::command('moderation:purge-content')->daily()->withoutOverlapping();

// Translation AI telemetry (docs/architecture/translation-engine.md): rows of
// translation_ai_provider_calls older than translation.telemetry.retention_days
// (90) are deleted in small batches. Nothing else is touched.
Schedule::command('translations:purge-ai-calls')->daily()->withoutOverlapping();

// Which English each project translation was made from (docs/architecture/
// translation-engine.md, "Outdated translations"): Translation Center records
// it with every save; this gives a translation saved some other way — a
// preset, the deploy's backfill — the English it stands beside now. It only
// adds records, never replaces one, so a change of English stays visible.
Schedule::command('translations:baseline-sources')->daily()->withoutOverlapping();

// Suggested changes to the site's own text (docs/i18n/project-translation-lifecycle.md):
// an accepted change the running release reads is marked as on the site, soon
// after a deploy; and what closed more than 12 months ago is deleted, with the
// batches it leaves empty. Waiting and accepted changes are never deleted.
Schedule::command('translations:settle-reviews')->hourly()->withoutOverlapping(60);
Schedule::command('translations:purge-reviews')->daily()->withoutOverlapping();

// What playing games recorded (docs/architecture/games.md): game events older
// than games.retention_days.events (400) and emails left in games older than
// games.retention_days.email_captures (365) are deleted in small batches.
// Attempts, answers and results are kept.
Schedule::command('games:purge-expired')->daily()->withoutOverlapping();

// Live games that stopped because a post they show left the site — hidden, deleted by its author, gone with an
// account: the administrators are told of each once.
Schedule::command('games:tell-of-stopped')->everyTenMinutes()->withoutOverlapping(10);

// Votes that waited for an account (docs/architecture/guest-votes.md): a
// guest's after the days Settings → Guest votes keeps them, an unconfirmed
// account's after the week such an account itself is kept.
Schedule::command('votes:purge-waiting')->daily()->withoutOverlapping();

// What guests' browsers gathered for Engagement that no account took
// (docs/architecture/engagement.md, "Guests"): kept as long as a guest's
// waiting votes are.
Schedule::command('engagement:purge-guest-facts')->daily()->withoutOverlapping();

// What Engagement learns from the site over time rather than from one action
// (docs/architecture/engagement.md, "What the site records"): comments kept
// through moderation for 48 hours, from where the last run stopped, a week
// back at most; and sign-up anniversaries at noon UTC, the one moment every
// member's own date is the day it is for them. The posts on the first page of
// Hot are recorded after the recount of hot scores, above. Each records a fact
// once, however often it runs.
Schedule::command('engagement:record-kept-comments')->hourly()->withoutOverlapping(60);
Schedule::command('engagement:record-anniversaries')->dailyAt('12:00')->withoutOverlapping(60);

// The medals members were given without a word each — for what they had already done, or while members did not see
// Engagement — told in one notice a member (docs/architecture/engagement.md, "On the site").
Schedule::command('engagement:tell-medal-summaries')->everyTenMinutes()->withoutOverlapping(30)->runInBackground();

// Streaks (docs/architecture/engagement.md, "Streaks"): the week's freezes each Monday, and the evening reminders, in
// each member's own time, every quarter of an hour.
Schedule::command('engagement:streaks --freezes')->dailyAt('00:05')->withoutOverlapping(60);
Schedule::command('engagement:streaks')->everyFifteenMinutes()->withoutOverlapping(15);

// Leaderboards (docs/architecture/engagement.md, "Leaderboards"): the periods over closed every hour — a week's on
// Monday's first hour, UTC.
Schedule::command('engagement:boards')->hourlyAt(5)->withoutOverlapping(60);

// Challenges (docs/architecture/engagement.md, "Challenges"): members out of time and challenges past their closing
// settled every quarter of an hour.
Schedule::command('engagement:challenges')->everyFifteenMinutes()->withoutOverlapping(15);

// What the tracker recorded (docs/architecture/traffic.md, "Retention"):
// visits after traffic.retention_days.visits (400) with their conversions,
// click details and postbacks after 90, spend figures and the block log after
// 400, in small batches. Sources, campaigns, prices and attributions stay.
Schedule::command('traffic:purge-expired')->daily()->withoutOverlapping();
Schedule::command('traffic:archive-quiet-campaigns')->dailyAt('02:40')->withoutOverlapping();

// What each step of the traffic is worth (docs/architecture/traffic.md,
// "Worth"): worked out from the matured visits at night, and again within
// five minutes of a change to the country groups; the chances of the goals
// with a price alone, of a change to those. Both share one overlap lock, so
// a run never revalues visits while the other does and an older run's values
// are never written over a newer one's; a change made during the nightly run
// is still caught by the next five-minute check.
Schedule::command('traffic:work-out-worth')->dailyAt('03:10')->createMutexNameUsing('traffic-work-out-worth')->withoutOverlapping(60)->runInBackground();
Schedule::command('traffic:work-out-worth --when-changed')->everyFiveMinutes()->createMutexNameUsing('traffic-work-out-worth')->withoutOverlapping(60)->runInBackground();

// The postbacks waiting to be told to ad networks (docs/architecture/
// traffic.md, "Postbacks"): the table is the queue, sent by this command in
// a process of its own, never by the one queue worker.
Schedule::command('traffic:send-postbacks')->everyMinute()->withoutOverlapping(5)->runInBackground();

// The pushes waiting in the outbox, sent by a process of their own — never by
// the one queue worker (docs/architecture/push.md, "Sending"). While web push
// is off only an administrator's tests go.
Schedule::command('push:send')->everyMinute()->withoutOverlapping(5)->runInBackground();
// Each person's push for the day, queued while their evening slot is open
// (docs/architecture/push.md, "The daily push"); push:send sends it at the hour.
Schedule::command('push:plan')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
// What the day brought each member, in one notice, in the evening of their own
// time (docs/architecture/notifications.md, "The evening's summary").
Schedule::command('notifications:tell-summaries')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
// Web push's records past their keeping (docs/architecture/push.md, "Retention").
Schedule::command('push:purge')->daily()->withoutOverlapping();

// The languages of posts and comments (docs/architecture/language-ranking.md):
// stale posts worked out again, then new texts checked by OpenAI, in a
// process of its own rather than on the job queue's one worker.
Schedule::command('languages:work')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Paid visits that came to rest, settled with the best worth they reached
// (docs/architecture/traffic.md, "Settling"): a postback for those whose
// networks ask for one.
Schedule::command('traffic:settle-visits')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Spend figures shared out over the visits they cover (docs/architecture/
// traffic.md, "Spend"), never in a web request.
Schedule::command('traffic:allocate-spend')->everyMinute()->withoutOverlapping(5)->runInBackground();

// The ad networks' APIs (docs/architecture/traffic.md, "Sync"): one process
// reads spend and campaigns and applies blocks; the block rule queues the
// sites and zones it calls bots or losing every five minutes, so a block
// reaches the network within minutes of the figures that call for it. A run
// with no source set to block by itself reads no figures. A run reads a
// month of figures per source and goes to the background; its overlap lock
// lasts an hour, longer than the slowest run, so two runs never share out
// one day's cap.
Schedule::command('traffic:sync-networks')->everyMinute()->withoutOverlapping(10)->runInBackground();
Schedule::command('traffic:block-losers')->everyFiveMinutes()->withoutOverlapping(60)->runInBackground();

// Analytics' own rows of the visits (docs/architecture/analytics.md, "What a
// tab reads"): every minute, the days whose visits still change, the older
// days something changed, and — until every day has been — the earlier days
// not filled yet, for up to 45 seconds; once a night the last
// analytics.rollup.recheck_days days again, a check that nothing was missed.
// Both share one overlap lock, so no day is written by two runs at once; it
// lasts ten minutes, longer than the nightly run, short enough that a
// scheduler killed mid-run holds Analytics back for minutes, not a day. The
// nightly run is registered first: at 03:25 both are due, the scheduler
// starts them in the order they are listed, and the one started second finds
// the lock taken and is skipped — so the minute's run gives way to the
// recheck, which reads those days anyway, and not the other way round. The
// minutes after it skip while it runs; the rows stay current enough for that.
Schedule::command('analytics:refresh-visits --recheck='.(int) config('analytics.rollup.recheck_days').' --seconds=540')->dailyAt('03:25')->createMutexNameUsing('analytics-refresh-visits')->withoutOverlapping(10)->runInBackground();
Schedule::command('analytics:refresh-visits')->everyMinute()->createMutexNameUsing('analytics-refresh-visits')->withoutOverlapping(10)->runInBackground();

// The figures of Growth → Analytics read ahead of the administrators
// (docs/architecture/analytics.md, "The figures kept, and read ahead"): every
// five minutes, each tab slow to read for the views likeliest to be opened,
// kept for everyone for analytics.read_cache_minutes (10) — longer than the
// next run takes to come — so an administrator opening one finds it read. A
// run reads nothing once no administrator opened the page for a day, or while
// the tabs read the visits themselves; it starts no read after four minutes,
// and goes to the background so the minute's other commands keep their time.
// Its overlap lock lasts ten minutes: a scheduler killed mid-run holds the
// next runs back for no longer than what was kept lasts.
Schedule::command('analytics:warm-figures')->cron('*/'.AnalyticsWarmFiguresCommand::EVERY_MINUTES.' * * * *')->withoutOverlapping(10)->runInBackground();

// The local IP location database (docs/architecture/geo.md). Every minute,
// but a run with nothing to do ends at once: each edition is checked once a
// day, sooner after a failure or when the administrator asks for a refresh.
// A download and its checks can take minutes, so the run goes to the
// background and keeps the minute's other commands on time; its overlap lock
// lasts an hour — longer than the slowest run, short enough that a scheduler
// killed mid-download stops updates for an hour, not a day. Two runs at once
// are kept apart by a file lock as well.
Schedule::command('geo:update')->everyMinute()->withoutOverlapping(60)->runInBackground();

// The list of throwaway mail domains a sign-up is checked against. A failed
// fetch or write leaves the list it had (DisposableDomainList).
Schedule::command('disposable:update')->weekly()->withoutOverlapping();

// Accounts that signed up with an email address and did not confirm one
// within a week (docs/architecture/user-lifecycle.md, "Unconfirmed
// accounts"): removed with everything they did, each asked again under lock.
// Staff, Personas and Google or Facebook sign-ins are never among them.
Schedule::command('users:purge-unconfirmed')->daily()->withoutOverlapping();

// What has no use once its moment passed (docs/legal/data-inventory.md):
// password reset tokens past their hour, and failed queue jobs — a contact
// message among them — after 30 days.
Schedule::command('auth:clear-resets')->daily()->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=720')->daily()->withoutOverlapping();

// The sample library's uploads no import points at any more: each is deleted
// the moment its import lets go of it, and this takes whatever a worker that
// died, or a disk that refused, left behind (StudioSampleFileStore::prune()).
Schedule::command('studio:prune-sample-files')->hourly()->withoutOverlapping();

// The Hot feed's stored score decays with a post's age, but a vote or a
// comment is what recalculates it: without this sweep a post nobody touches
// keeps the score it had at its last activity, and stays on top of Hot. Each
// post is recalculated under its own lock, the one votes and comments take.
// Its overlap lock lasts an hour, not the default day: a scheduler killed in
// the middle of a sweep would otherwise stop the decay for a day.
// Declared last: it is the hour's heaviest pass, run in the scheduler's own
// process so that a restore waiting for schedule:run waits for it too, and
// the minute's other tasks start before it rather than behind it.
Schedule::command('posts:recalculate-hot-scores')->hourly()->withoutOverlapping(60)
    // The posts on the first page of Hot for Engagement, read from the scores just recounted. After every recount,
    // not only one that succeeded: the recount goes on past a post it cannot recalculate and then fails, so one post
    // that always fails would otherwise stop every author hearing their post reached Hot.
    ->after(fn () => Artisan::call('engagement:record-hot-posts'));
