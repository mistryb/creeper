<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The creep a visitor can run from the landing page.
 *
 * One row per run, and one per time somebody asked: a website asked for twice
 * in a day is run once, and the second row is how we know it was wanted again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sample_creeps', function (Blueprint $table) {
            // Unguessable, because the id is all it takes to read one.
            $table->uuid('id')->primary();
            $table->string('host')->index();
            $table->string('url');
            $table->string('status');
            $table->string('company')->nullable();
            $table->json('competitors')->nullable();
            $table->json('report')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('prompt_tokens')->nullable();
            $table->unsignedInteger('completion_tokens')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });

        Schema::create('sample_creep_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('sample_creep_id')->constrained()->cascadeOnDelete();
            $table->string('host')->index();

            // A keyed hash of the visitor's address, never the address.
            $table->string('visitor', 64)->index();

            // Whether this request started the run, or was shown one that
            // already existed.
            $table->boolean('fresh');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_creep_requests');
        Schema::dropIfExists('sample_creeps');
    }
};
