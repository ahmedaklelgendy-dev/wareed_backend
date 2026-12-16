<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->text('name');
            $table->string('phone', 64)->unique();
            $table->text('password_hash');
            $table->integer('token_version')->default(0);
            $table->string('blood_type', 10);
            $table->string('governorate_id', 64)->nullable();
            $table->string('district_id', 64)->nullable();
            $table->boolean('is_available')->default(true);
            $table->boolean('notifications_enabled')->default(true);
            $table->timestampTz('last_donation_at')->nullable();
            $table->integer('donations_count')->default(0);
            $table->text('fcm_token')->nullable();
            $table->text('avatar_url')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('hospitals', function (Blueprint $table) {
            $table->increments('id');
            $table->text('name_ar');
            $table->text('name_en')->nullable();
            $table->string('governorate_id', 64);
            $table->string('district_id', 64)->nullable();
            $table->double('latitude');
            $table->double('longitude');
            $table->string('source', 64);
            $table->string('source_ref', 191)->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['source', 'source_ref']);
            $table->index(['governorate_id', 'district_id'], 'hospitals_location_idx');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('author_id');
            $table->string('type', 32);
            $table->text('text')->nullable();
            $table->string('blood_type', 10)->nullable();
            $table->integer('bags_needed')->nullable();
            $table->integer('bags_collected')->default(0);
            $table->text('hospital_name')->nullable();
            $table->unsignedInteger('hospital_id')->nullable();
            $table->string('governorate_id', 64)->nullable();
            $table->string('district_id', 64)->nullable();
            $table->json('district_ids')->nullable();
            $table->string('urgency', 32)->nullable();
            $table->timestampTz('deadline')->nullable();
            $table->string('contact_phone', 64)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 32)->default('open');
            $table->boolean('is_verified')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->nullable();

            $table->foreign('author_id')->references('id')->on('users');
            $table->foreign('hospital_id')->references('id')->on('hospitals');
            $table->index(['type', 'status', 'blood_type'], 'posts_feed_idx');
        });

        Schema::create('pledges', function (Blueprint $table) {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('donor_id');
            $table->string('status', 32);
            $table->timestampTz('confirmed_at')->nullable();
            $table->boolean('show_in_ticker')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['post_id', 'donor_id']);
            $table->foreign('post_id')->references('id')->on('posts');
            $table->foreign('donor_id')->references('id')->on('users');
            $table->index('donor_id', 'pledges_donor_idx');
            $table->index(['status', 'show_in_ticker', 'updated_at'], 'pledges_ticker_idx');
        });

        Schema::create('password_resets', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->text('code_hash');
            $table->timestampTz('expires_at');
            $table->integer('attempts')->default(0);
            $table->boolean('used')->default(false);
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_resets');
        Schema::dropIfExists('pledges');
        Schema::dropIfExists('posts');
        Schema::dropIfExists('hospitals');
        Schema::dropIfExists('users');
    }
};
