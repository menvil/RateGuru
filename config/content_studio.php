<?php

/*
|--------------------------------------------------------------------------
| Content Studio
|--------------------------------------------------------------------------
|
| Settings of Content Studio's own integrations. See
| docs/architecture/studio-plans.md.
|
| Nothing here is needed to boot. Generation is off unless
| CONTENT_STUDIO_OPENAI_ENABLED is true and CONTENT_STUDIO_OPENAI_API_KEY is
| set — the local, CI and freshly provisioned state is off — and while it is
| off the application, its queues and the admin run exactly as they do with
| it on; a photo is stored without an analysis, the editor's photo analysis
| and text suggestion cards say they are not configured, the sample library
| reads no file, and nothing is sent.
|
*/

return [

    // The Content Studio integration: OpenAI's Responses API, its key, base
    // URL and switch, shared by every call Content Studio makes — the post
    // written from its photo, the thread, and the sample library's reading.
    //
    // Its own key and settings — not Translation AI's: the two are switched,
    // billed and rotated apart. The key lives only in the target's
    // shared/.env, never in the repository.
    'image_analysis' => [
        // true, 1, yes or on; anything else, or nothing, leaves it off.
        'enabled' => filter_var(env('CONTENT_STUDIO_OPENAI_ENABLED', false), FILTER_VALIDATE_BOOL),
        'api_key' => env('CONTENT_STUDIO_OPENAI_API_KEY'),
        // The sample library's model; the post and the thread have their own below.
        'model' => env('CONTENT_STUDIO_OPENAI_MODEL', 'gpt-6.2-sol'),
        'base_url' => env('CONTENT_STUDIO_OPENAI_BASE_URL', 'https://api.openai.com/v1'),

        // The most of a stored photo that is read to be sent. The ~1280 px
        // feed variant is used when there is one, so this is seldom near.
        'max_image_bytes' => 8 * 1024 * 1024,

        // An attempt still waiting or running this long after it was
        // requested or started is taken as lost — its worker died, or no
        // worker took it — and may be started again. Well past the job's own
        // timeout, so a second attempt never runs beside a live first one.
        'stale_after_seconds' => 180,
    ],

    // The post written from its photo: one request with the photo that
    // describes it for the editors — the analysis, with what a visitor
    // notices — and writes the post's title and description options, on the
    // slots the sample library gives (docs/architecture/studio-plans.md,
    // "Post text suggestions"). Made by a queued job
    // (AnalyzeStudioPlanImageJob), never retried by itself.
    'post_generation' => [
        // Its own setting, so it can change apart from the thread's.
        'model' => env('CONTENT_STUDIO_OPENAI_MODEL', 'gpt-6.2-sol'),

        // Seconds, nested inside the job's 80 s timeout and the Redis queue's
        // 90 s retry_after.
        'connect_timeout' => 5,
        'timeout' => 70,

        // The analysis, ten titles and three descriptions with the JSON
        // around them; an answer that would need more comes back incomplete,
        // and is refused as such.
        'max_output_tokens' => 4000,

        // How many title and description options one request writes.
        'title_options' => 10,
        'description_options' => 3,
    ],

    // The thread: the comments under a draft's post, each on a slot the code
    // made from a real comment of the sample library and given to a Persona
    // that writes its language, or one comment written again on its own slot
    // — on an administrator's explicit request, one generation at a time,
    // made by a queued job (GenerateStudioDiscussionJob), never retried by
    // itself but for one more request for the comments the checks turned
    // down. What comes back is a proposal; nothing reaches the plan's
    // discussion until an administrator takes it in.
    'discussion_generation' => [
        // Its own setting, so it can change apart from the post's.
        'model' => env('CONTENT_STUDIO_OPENAI_MODEL', 'gpt-6.2-sol'),

        // Seconds, nested inside the job's 80 s timeout and the Redis queue's
        // 90 s retry_after. The second request, for the comments turned
        // down, is made only while the job has time left for it.
        'connect_timeout' => 5,
        'timeout' => 70,

        // Forty comments with the JSON around them; a thread that would
        // need more comes back incomplete, and is refused as such.
        'max_output_tokens' => 8000,

        // A generation still waiting or running this long after it was
        // requested or started is taken as lost, and another may be asked for.
        'stale_after_seconds' => 180,

        // The most comments one thread has — a discussion's own bound
        // (StudioDiscussionValidationRules::MOST_NODES) at most — and how
        // many a thread has until an administrator sets another number.
        'max_nodes' => 40,
        'default_comments' => 15,
    ],

    // Comments for a post already published — a Studio post or a member's
    // (docs/architecture/studio-plans.md, "Comments for a published post").
    'boost' => [
        // The most comments already under the post a thread is written with,
        // the latest ones: as context, members' by an alias only.
        'context_comments' => 60,

        // About how long a thread's new comments spread over after its
        // start; replies to comments already there come after those, wherever
        // they fall.
        'spread_seconds' => 21600,
    ],

    // What `studio:generation:measure` prices a run at, roughly: USD per
    // million tokens, by the model that answered — or the model a dated
    // snapshot is of — written as strings, each read from the provider's own
    // page: a model not listed is never guessed at, and the run says its cost
    // is unknown.
    //
    // gpt-6.2-sol at OpenAI's standard rates, as its model page
    // (developers.openai.com/api/docs/models/gpt-6.2-sol) lists them on
    // 2026-12-09; batch, fast and long-context requests are priced otherwise.
    'pricing' => [
        'gpt-6.2-sol' => ['input' => '2.00', 'output' => '10.00'],
    ],

    // The sample library: files of real writing — a forum's JSON, a page's
    // HTML, a CSV, plain text or a screenshot — an administrator uploads, read
    // by OpenAI's Responses API into labelled samples that wait for the
    // administrator's review before anything is kept
    // (docs/architecture/studio-sample-library.md). A file is cut into pieces,
    // and each piece is one request made by a queued job of its own
    // (ReadStudioSampleImportPieceJob), one after another — the next queued
    // only once one is read, so other work on the queue goes on between them —
    // and never retried by itself; a piece too dense to read whole is read
    // in halves instead.
    //
    // The key, the model, the base URL and whether it is on at all are photo
    // analysis's above: one Content Studio integration, switched on and off
    // as one. Only what is particular to reading samples is here.
    'sample_library' => [
        // Seconds, nested inside the job's 80 s timeout and the Redis queue's
        // 90 s retry_after. A piece is the longest input Content Studio sends.
        'connect_timeout' => 5,
        'timeout' => 70,

        // Some two hundred samples with their labels and the JSON around
        // them, at 60 to 75 tokens a sample; a piece that would need more
        // comes back incomplete, and is read in halves.
        'max_output_tokens' => 16000,

        // The most of a file one request carries, in bytes, by how much
        // writing its format holds: a JSON file — mostly keys and metadata —
        // cut between its list's items or its lines; text, CSV, Markdown,
        // pasted text and HTML — nearly all writing, so far less of it fits
        // what one answer can hold in time — between their lines.
        'piece_bytes' => 120000,
        'text_piece_bytes' => 12000,

        // The largest file taken, in bytes; a larger one, or an empty one, is
        // refused by the drop zone and stores nothing.
        'max_file_bytes' => 4 * 1024 * 1024,

        // An import still waiting or reading this long after it was asked
        // for, or after its last part was read, is shown as stalled — its
        // worker died, or its next part waits behind a long queue. Well past
        // a part's own timeout. Any import not yet saved may be discarded.
        'stale_after_seconds' => 300,
    ],

    // Running approved plans: the actions `studio:dispatch-due` hands to the
    // queue every minute (ExecuteStudioActionJob) and takes back when they
    // were lost. Whether it runs at all is the project's
    // `content_studio_execution_enabled` flag, off until switched on.
    'actions' => [
        // Actions sent, and taken back, by one run of the dispatcher.
        'batch_size' => 50,

        // How many times an action is sent before it is given up as failed
        // (`attempts_exhausted`). A first send counts, and so does every
        // send after one was lost; claiming and finishing never do, nor does
        // a send that met the Persona's posting limit and was sent back.
        'max_attempts' => 3,

        // How many times an action may be sent back for its Persona's posting
        // limit before it is given up as failed (`rate_limited`): 48 of the
        // upload limit's ten-minute windows, eight hours — a backlog of some
        // 240 posts for one Persona, published five at a time.
        'max_deferrals' => 48,

        // A sent action no worker has claimed this long after it was sent
        // was lost on its way — Redis, a worker of an older release, a
        // queue flushed — and is sent again.
        'dispatched_stale_after_seconds' => 900,

        // A claimed action still running this long after it was claimed
        // belongs to a worker that died: past the job's 75 s timeout, inside
        // which Laravel ends it, and the 90 s Redis retry_after. It is sent
        // again; whatever that worker had begun was rolled back with it.
        'running_stale_after_seconds' => 180,
    ],

];
