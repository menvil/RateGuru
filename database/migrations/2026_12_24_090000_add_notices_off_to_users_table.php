<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The kinds of notices a member switched off in their bell (NoticeKind); null while none is.
        Schema::table('users', function (Blueprint $table) {
            $table->json('notices_off')->nullable()->after('notify_followed_author_posts');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notices_off');
        });
    }
};
