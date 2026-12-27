<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Content lifecycle retention
    |--------------------------------------------------------------------------
    |
    | Raw values, deliberately NOT coerced here — validation lives in the
    | strict resolvers (App\Support\ContentLifecycle\*), which fail closed on
    | anything invalid: a misconfigured value must stop destructive cleanup,
    | never silently become 0.
    |
    | comments.author_delete_retention_days: how long a purely author-deleted
    | leaf comment stays in the database before the daily cleanup may
    | physically remove it. The same term as a post's (config/posts.php).
    |
    | moderation.content_retention_days: how long FINALIZED moderation
    | removals (Hidden + moderation_removed_at) are retained before physical
    | purge. Empty/absent means DISABLED: finalized moderation content is
    | retained indefinitely until an operator explicitly enables a policy.
    | Ordinary reversible Hidden content NEVER purges regardless of this
    | value.
    |
    */

    'comments' => [
        'author_delete_retention_days' => 21,
    ],

    'moderation' => [
        'content_retention_days' => env('MODERATION_CONTENT_RETENTION_DAYS'),
    ],

];
