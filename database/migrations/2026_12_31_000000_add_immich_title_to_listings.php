<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The album's title in Immich, when it isn't the one on the site (empty = the same)
    public function up(): void
    {
        if (! Schema::hasColumn('listings', 'immich_title')) {
            Schema::table('listings', fn (Blueprint $table) => $table->string('immich_title')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('immich_title'));
    }
};
