<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The times the visitor of a paid click was on the site while it
        // still held their browser: no visit of its own is recorded
        // meanwhile. Gone with the click.
        Schema::create('traffic_visit_stays', function (Blueprint $table) {
            $table->foreignId('visit_id')->constrained('traffic_visits')->cascadeOnDelete();
            $table->dateTime('began_at');
            // The last thing done with no silence as long as ends a session since the first.
            $table->dateTime('last_at');

            // Led by visit_id: the index the foreign key's lookups go through too.
            $table->primary(['visit_id', 'began_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_visit_stays');
    }
};
