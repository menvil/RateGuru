<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A question's regional scale (RatingScale): the answers visitors
        // from its countries see in place of the question's own, each lying
        // over a stretch of the question's own answers. Configuration owned
        // by its question, as the options are: it goes with the question,
        // and a scale someone answered in cannot go at all, since its options
        // carry the votes (they restrict) and go with it.
        Schema::create('rating_scales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rating_group_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            // What the admin calls it ("CIS", "United States"): visitors see their country's name instead.
            $table->string('name');
            // The ISO 3166-1 alpha-2 codes (App\Support\Geo\Countries) whose visitors see it.
            $table->json('countries');
            // Letters or numbers ("AA", "0–5+"): its answers read the same in every language, none to translate.
            $table->boolean('same_in_every_language')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['rating_group_id', 'key']);
            // What an option's scale is checked against: a scale of the option's own question.
            $table->unique(['id', 'rating_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rating_scales');
    }
};
