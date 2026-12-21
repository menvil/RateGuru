<?php

use App\Services\Media\Classification\NudeNetClassifier;
use App\Services\Media\Classification\OpenAiModerationClassifier;
use App\Support\Configuration\EnvironmentValue;

// NudeNet's launcher, where install-bootstrap-runtime puts it.
$nudenetLauncher = '/usr/local/bin/rateguru-nudenet';

return [
    /*
    |--------------------------------------------------------------------------
    | Media disks
    |--------------------------------------------------------------------------
    |
    | These name Laravel filesystem disks (see config/filesystems.php), not a
    | storage provider. Moving from local storage to S3 (with or without a
    | CDN in front of it) — or to any other disk — is a matter of changing
    | the disk's own driver/url configuration, not this file or any code.
    |
    */

    'disks' => [
        'public' => env('MEDIA_PUBLIC_DISK', 'public'),
        // Uploads nobody may fetch yet: a video as it arrived, until it has
        // been processed into what pages play. Laravel's own private disk,
        // on every target alike, so it is no key a target's environment has
        // to supply.
        'private' => 'local',
    ],

    /*
    |--------------------------------------------------------------------------
    | Media directories
    |--------------------------------------------------------------------------
    |
    | Base directory each media kind is stored under, within its disk.
    | MediaPathGenerator appends a collision-resistant, kind-specific path
    | beneath these.
    |
    */

    'directories' => [
        'post_images' => 'media/post-images',
        'post_videos' => 'media/post-videos',
        // A video upload as it arrived, on the private disk, until it has
        // been processed.
        'originals' => 'media/originals',
        'avatars' => 'media/avatars',
        // A medal's picture, and each tier's (docs/architecture/engagement.md, "Medals").
        'medals' => 'media/medals',
    ],

    /*
    |--------------------------------------------------------------------------
    | Variant write lock
    |--------------------------------------------------------------------------
    |
    | MediaVariantWriter serializes the whole write lifecycle (file write + DB
    | upsert + failure cleanup) for a given asset+variant name behind a
    | Cache::lock() keyed on both, so two workers regenerating the same
    | variant concurrently can't write/delete the same deterministic path out
    | from under each other. wait_seconds is how long a writer blocks for the
    | lock before giving up (LockTimeoutException); ttl_seconds is the lock's
    | own auto-release safety net if a holder crashes without releasing it.
    |
    */

    'variant_lock' => [
        'wait_seconds' => max(1, EnvironmentValue::integer(env('MEDIA_VARIANT_LOCK_WAIT_SECONDS'), 30)),
        'ttl_seconds' => max(1, EnvironmentValue::integer(env('MEDIA_VARIANT_LOCK_TTL_SECONDS'), 60)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media lifecycle
    |--------------------------------------------------------------------------
    |
    | Soft-deleting a MediaAsset (avatar replacement, an unreferenced asset
    | released after a user account is deleted) never removes its physical
    | file immediately — purge_grace_days is how long it stays soft-deleted,
    | still on disk, before media:purge is allowed to force-delete it (and
    | only once it's also unreferenced — see MediaReferenceChecker). This is
    | a recovery window, not a UI-facing undo feature.
    |
    | orphan_grace_hours guards physical-orphan detection specifically: a
    | file on disk with no matching MediaAsset/MediaVariant row at all is
    | only ever a *candidate* once it's older than this — an in-flight
    | upload from moments ago must never be flagged mid-write.
    |
    | purge_lock mirrors variant_lock's Cache::store('database') pattern
    | (see MediaVariantWriter), but media:purge takes a single non-blocking
    | attempt per asset rather than waiting, so only a ttl_seconds knob is
    | needed — see MediaLifecycleService::purgeLock().
    |
    */

    'lifecycle' => [
        'purge_grace_days' => max(0, EnvironmentValue::integer(env('MEDIA_PURGE_GRACE_DAYS'), 7)),
        'orphan_grace_hours' => max(0, EnvironmentValue::integer(env('MEDIA_ORPHAN_GRACE_HOURS'), 24)),
        'purge_lock' => [
            'ttl_seconds' => max(1, EnvironmentValue::integer(env('MEDIA_PURGE_LOCK_TTL_SECONDS'), 60)),
        ],
        // How long a video's original is kept after it was processed, and
        // the files of one that failed: long enough to look into a complaint
        // or a failure, then gone (media:sweep-videos).
        'video_original_retention_days' => 7,
        // How long an upload may stay Processing before media:sweep-videos
        // takes its job for lost and fails it. Far past every retry a job
        // makes, so a worker that was down or a queue that backed up for a
        // few hours delays uploads rather than failing them.
        'video_stuck_after_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Media diagnostics
    |--------------------------------------------------------------------------
    |
    | RunMediaAuditJob's own Cache::store('database') lock (same pattern as
    | purge_lock above, keyed "media-audit:full"), a single non-blocking
    | attempt: a second full audit dispatched while one is already running
    | fails fast (MediaAuditAlreadyRunningException) rather than queueing up
    | behind it. ttl_seconds is generous relative to purge_lock's because a
    | full audit (a DB sweep plus a filesystem directory listing) can
    | legitimately run much longer than a single purge attempt — it's a
    | crash-safety net, not the expected run time. The default here
    | (3660s) is deliberately longer than RunMediaAuditJob::$timeout
    | (3600s) — a shorter TTL would let the lock expire mid-run and allow a
    | second full audit to start concurrently, exactly what it exists to
    | prevent. RunMediaAuditJob::lockTtlSeconds() additionally enforces this
    | relationship at runtime (max(this value, $timeout + 60)) regardless of
    | what this env var is actually set to, so a misconfigured value here
    | can't reintroduce the race — it only ever raises the effective floor.
    |
    | audit_run_retention: how many MediaAuditRun snapshots (and their
    | MediaAuditIssue rows, which cascade-delete with them) RunMediaAuditJob
    | keeps after each successful completion — no separate scheduler prunes
    | these.
    |
    */

    'diagnostics' => [
        'audit_lock' => [
            'ttl_seconds' => max(1, EnvironmentValue::integer(env('MEDIA_AUDIT_LOCK_TTL_SECONDS'), 3660)),
        ],
        'audit_run_retention' => max(1, EnvironmentValue::integer(env('MEDIA_AUDIT_RUN_RETENTION'), 30)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Video tools
    |--------------------------------------------------------------------------
    |
    | ffmpeg and ffprobe are the pinned static build install-bootstrap-runtime
    | installs on every host (FFMPEG_* in
    | infrastructure/config/external-runtimes/versions.env), and CI installs
    | the same one; locally, `brew install ffmpeg`. Every run goes through
    | MediaToolRunner — an argument list, never a shell line — and every
    | input through FfmpegInput's whitelists. probe_timeout_seconds bounds
    | one ffprobe read: reading a container's headers takes well under a
    | second, so the bound only matters for a file built to stall it.
    |
    | A bare binary name is looked up on PATH, then in search_directories, in
    | order — PHP-FPM workers run with no PATH at all. /usr/local/bin is where
    | install-bootstrap-runtime installs the pinned ffmpeg build, so it comes
    | before /usr/bin, where a host prepared earlier may still carry Ubuntu's
    | own, older ffmpeg.
    |
    */

    'video' => [
        'ffmpeg_binary' => 'ffmpeg',
        'ffprobe_binary' => 'ffprobe',
        'search_directories' => ['/usr/local/bin', '/usr/bin'],
        'probe_timeout_seconds' => 30,
        // One ffmpeg run (a rendition or the poster). A 90-second clip at
        // 1080 takes a few minutes on two threads; ProcessVideoAssetJob's
        // own timeout bounds all of them together.
        'transcode_timeout_seconds' => 600,
        // One frame taken for the content classifiers: a seek and a decode.
        'frame_timeout_seconds' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Content classification
    |--------------------------------------------------------------------------
    |
    | The classifiers every new post's photo, video or GIF is shown to
    | (docs/architecture/content-rating.md): each a container binding of a
    | MediaContentClassifier, and its mode — 'shadow' (recorded, deciding
    | nothing) or 'active'. With none nothing is queued.
    |
    |   ['classifier' => SomeClassifier::class, 'mode' => 'shadow']
    |
    */

    'classification' => [
        // Both active, deciding the rating by the thresholds below, in this
        // order:
        //   - NudeNet, wherever install-bootstrap-runtime installed its
        //     launcher, but never under the test suite, which stands in for
        //     it. The configuration is cached when a release is deployed, so
        //     a host given NudeNet after that uses it from its next deploy;
        //   - OpenAI's moderation, wherever its key is set, cascading: asked
        //     only about what NudeNet did not find NSFW, so less is sent out.
        'classifiers' => array_values(array_filter([
            is_executable($nudenetLauncher) && env('APP_ENV') !== 'testing'
                ? ['classifier' => NudeNetClassifier::class, 'mode' => 'active']
                : null,
            filled(env('MEDIA_CLASSIFICATION_OPENAI_API_KEY'))
                ? ['classifier' => OpenAiModerationClassifier::class, 'mode' => 'active', 'cascade' => true]
                : null,
        ])),

        // From which score an active classifier's answer makes a picture
        // NSFW, per classifier and category (ContentRatingDecider). Set on
        // the project's labelled set (1,375 photos, 2026-11-30): together
        // they caught 95% of NSFW and flagged 3% of SFW. NudeNet at 0.45
        // sees exposed breasts and genitals; OpenAI's one sexual score,
        // which also leans to lingerie, only when it is near certain.
        'nsfw_thresholds' => [
            'nudenet' => ['breast_exposed' => 0.45, 'genitals_exposed' => 0.45],
            'openai-moderation' => ['sexual' => 0.95],
        ],

        // OpenAI's moderation endpoint (OpenAiModerationClassifier): free,
        // one request per photo or video frame. Its own key, apart from
        // Translation AI's and Content Studio's, supplied in the target's
        // .env alone.
        'openai' => [
            'api_key' => env('MEDIA_CLASSIFICATION_OPENAI_API_KEY'),
            // A dated model, not the -latest alias: answers are kept and
            // looked up by model version, so a new model is a deliberate
            // change here, and assets are asked again under it. The alias
            // answered the same on the project's checks (2026-11-30).
            'model' => 'omni-moderation-2024-09-26',
            'base_url' => 'https://api.openai.com/v1',
            // Seconds, per request: an answer usually takes under a second.
            'connect_timeout' => 5,
            'timeout' => 30,
            // Seconds for every frame of one asset together. With the wait
            // for another run (120), the frames' own 300 and NudeNet's 120,
            // inside ClassifyMediaAssetJob's 900.
            'total_timeout' => 240,
        ],

        // NudeNet's 640m model on the host (NudeNetClassifier), through the
        // launcher install-bootstrap-runtime installs: one run per asset,
        // every frame in it, on two CPU threads.
        'nudenet' => [
            'binary' => $nudenetLauncher,
            'model' => '640m',
            // Seconds for one run: a video's 31 frames take under a minute on
            // a host's CPU. With the wait for another run (120), the frames'
            // 300 and OpenAI's 240, inside ClassifyMediaAssetJob's 900.
            'timeout' => 120,
        ],

        // How long a job waits for another run for the same asset to finish
        // before leaving the asset to it (ClassifyMediaAssetJob).
        'run_wait_seconds' => 120,
    ],
];
