<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique(); // host URLs, so event ids can't be guessed or counted
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('timezone')->default('UTC');
            $table->string('location_name')->nullable();
            $table->string('location_address')->nullable();
            $table->string('cover_image_path')->nullable();
            $table->string('theme')->nullable();
            $table->string('state')->default('draft')->index();
            $table->string('access')->default('invite_only');
            $table->boolean('details_public')->default(true);
            $table->dateTime('rsvp_deadline')->nullable();
            $table->json('response_options');
            $table->unsignedSmallInteger('default_extra_guests')->nullable()->default(0); // null = unlimited
            $table->boolean('show_guest_list')->default(false);
            $table->string('public_token', 32)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
