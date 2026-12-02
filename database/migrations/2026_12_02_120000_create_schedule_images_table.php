<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('schedule_images', function (Blueprint $table) {
            $table->id();
            $table->string('provider');
            // The image's path at the provider, which changes with every new image
            $table->string('source_path');
            $table->string('source_url');
            $table->string('option_key');
            $table->string('storage_path');
            $table->string('image_hash', 64);
            // The date read from the image's title, and the one expected from the option
            $table->date('title_date')->nullable();
            $table->date('expected_date');
            $table->date('date');
            $table->json('slots');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('fetched_at');
            $table->timestamps();

            $table->unique(['provider', 'source_path']);
            $table->index(['provider', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_images');
    }
};
