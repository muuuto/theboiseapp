<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // One optional audio clip per album (a song, a recording made there): the file is private,
    // on the local disk under album-audio/{album id}/
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            if (! Schema::hasColumn('listings', 'audio_path')) {
                $table->string('audio_path')->nullable();
            }
            if (! Schema::hasColumn('listings', 'audio_title')) {
                $table->string('audio_title', 150)->nullable();
            }
            if (! Schema::hasColumn('listings', 'audio_mime')) {
                $table->string('audio_mime', 100)->nullable();
            }
            if (! Schema::hasColumn('listings', 'audio_size')) {
                $table->unsignedInteger('audio_size')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn(['audio_path', 'audio_title', 'audio_mime', 'audio_size']));
    }
};
