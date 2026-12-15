<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changes suggested to the site's own text: a line's translation into one
 * language, or its English, as a translator proposed it and why, with what
 * the line read then — and what became of it: waiting, accepted (with the
 * text accepted, which the administrator may have edited), rejected with a
 * reason, withdrawn, or closed because the line changed or another suggestion
 * was accepted. Nothing here is read by the site: a suggestion reaches it only
 * through a release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_text_suggestions', function (Blueprint $table) {
            $table->id();

            // The language changed, `en` for the English itself, and the line's key as __() takes it.
            $table->string('locale', 35);
            $table->string('key', 191);
            // translation | english | question (SiteTextSuggestionKind).
            $table->string('kind', 20);

            // What the line read when it was suggested — and, for a translation, the English it
            // translated then, so a release changing either tells the suggestion outdated — what
            // was proposed, and why.
            $table->text('current');
            $table->text('english')->nullable();
            $table->text('proposed');
            $table->text('why')->nullable();

            // open | accepted | live | answered | rejected | withdrawn | outdated | superseded (SiteTextSuggestionStatus).
            $table->string('status', 20);
            // Who suggested and who decided. An account is never deleted, only made a tombstone, so both keep naming it.
            $table->foreignId('author_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            // What was accepted — the proposal, or the administrator's edit of it — and why one was not.
            $table->text('accepted')->nullable();
            $table->text('reason')->nullable();
            // The suggestion whose acceptance closed this one, so taking that back opens this again.
            $table->foreignId('superseded_by')->nullable()->index()->constrained('site_text_suggestions')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'locale'], 'site_text_suggestions_status_locale_index');
            $table->index(['locale', 'key'], 'site_text_suggestions_locale_key_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_text_suggestions');
    }
};
