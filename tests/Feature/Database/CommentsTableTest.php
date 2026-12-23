<?php

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates comments table with required columns', function () {
    expect(Schema::hasTable('comments'))->toBeTrue();
    expect(Schema::hasColumns('comments', [
        'id',
        'post_id',
        'user_id',
        'body',
        'status',
        'reports_count',
        'created_at',
        'updated_at',
        'deleted_at',
    ]))->toBeTrue();
});

it('gives a comment written without a status one it can be read back with', function () {
    $post = Post::factory()->published()->create();
    $id = DB::table('comments')->insertGetId([
        'post_id' => $post->id,
        'user_id' => User::factory()->create()->id,
        'body' => 'Written straight to the table.',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Comment::query()->findOrFail($id)->status)->toBe(CommentStatus::Visible);
});

it('makes a comment the old default left unreadable a visible one', function () {
    $post = Post::factory()->published()->create();
    $id = DB::table('comments')->insertGetId([
        'post_id' => $post->id,
        'user_id' => User::factory()->create()->id,
        'body' => 'From before.',
        'status' => 'published',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require base_path('database/migrations/2026_11_07_120000_default_comment_status_to_visible.php');
    $migration->up();

    expect(Comment::query()->findOrFail($id)->status)->toBe(CommentStatus::Visible);

    // Rolled back, only the default returns: the row stays readable.
    $migration->down();
    $default = collect(Schema::getColumns('comments'))->firstWhere('name', 'status')['default'];

    expect((string) $default)->toContain('published')
        ->and(Comment::query()->findOrFail($id)->status)->toBe(CommentStatus::Visible);
});

it('reads a thread\'s visible replies in order from one index, and drops it on the way down', function () {
    $migration = require database_path('migrations/2026_12_23_010000_add_reply_order_index_to_comments_table.php');
    $columns = fn (): array => collect(Schema::getIndexes('comments'))->pluck('columns')->all();
    $ledByParent = fn (): bool => collect($columns())->contains(fn (array $index): bool => $index[0] === 'parent_id');

    expect(Schema::hasIndex('comments', 'comments_parent_status_created_index'))->toBeTrue()
        ->and($columns())->toContain(['parent_id', 'status', 'created_at', 'id']);

    $migration->down();
    // The foreign key on the parent keeps an index of its own on every engine.
    expect(Schema::hasIndex('comments', 'comments_parent_status_created_index'))->toBeFalse()
        ->and($ledByParent())->toBeTrue();

    $migration->up();
    expect(Schema::hasIndex('comments', 'comments_parent_status_created_index'))->toBeTrue()
        ->and($ledByParent())->toBeTrue();
});
