<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('post_reactions', function (Blueprint $table) {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('user_id');
            $table->smallInteger('value');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['post_id', 'user_id']);
            $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users');
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('reporter_id');
            $table->string('reason', 64);
            $table->text('details')->nullable();
            $table->string('status', 32)->default('open');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['post_id', 'reporter_id']);
            $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade');
            $table->foreign('reporter_id')->references('id')->on('users');
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('type', 64);
            $table->unsignedInteger('post_id')->nullable();
            $table->text('title');
            $table->text('body');
            $table->json('params')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade');
            $table->index(['user_id', 'id'], 'notifications_user_idx');
        });

        Schema::create('request_followups', function (Blueprint $table) {
            $table->unsignedInteger('post_id')->primary();
            $table->integer('reminder_count')->default(0);
            $table->timestampTz('last_reminded_at')->useCurrent();

            $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade');
        });

        Schema::create('content_documents', function (Blueprint $table) {
            $table->string('slug', 128)->primary();
            $table->json('document');
            $table->string('version', 64);
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('donation_cases', function (Blueprint $table) {
            $table->increments('id');
            $table->text('title');
            $table->text('description');
            $table->text('hospital_name');
            $table->string('governorate_id', 64)->nullable();
            $table->text('image_url')->nullable();
            $table->text('report_image_url')->nullable();
            $table->integer('goal_amount');
            $table->integer('collected_amount')->default(0);
            $table->integer('donors_count')->default(0);
            $table->string('transfer_type', 32)->default('bank');
            $table->text('transfer_label')->nullable();
            $table->text('transfer_number')->nullable();
            $table->string('status', 32)->default('active');
            $table->boolean('show_in_ticker')->default(true);
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['status', 'id'], 'donation_cases_list_idx');
        });

        Schema::create('donation_updates', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('case_id');
            $table->text('text');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('case_id')->references('id')->on('donation_cases')->onDelete('cascade');
            $table->index(['case_id', 'id'], 'donation_updates_case_idx');
        });

        Schema::create('donation_receipts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('donation_id');
            $table->unsignedInteger('user_id');
            $table->text('image_url');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('donation_id')->references('id')->on('donation_cases')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->index(['donation_id', 'id'], 'donation_receipts_case_idx');
            $table->index('user_id', 'donation_receipts_user_idx');
        });

        Schema::create('app_config', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('android_min_version', 32)->default('1.0.0');
            $table->string('android_latest_version', 32)->default('1.0.0');
            $table->string('ios_min_version', 32)->default('1.0.0');
            $table->string('ios_latest_version', 32)->default('1.0.0');
            $table->boolean('force_update')->default(false);
            $table->text('android_url')->default('');
            $table->text('ios_url')->default('');
            $table->text('message_ar');
            $table->text('message_en');
            $table->boolean('ticker_enabled')->default(true);
            $table->integer('ticker_limit')->default(15);
            $table->string('ticker_source', 64)->default('all');
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::table('app_config')->insertOrIgnore([
            'id' => 1,
            'android_min_version' => '1.0.0',
            'android_latest_version' => '1.0.0',
            'ios_min_version' => '1.0.0',
            'ios_latest_version' => '1.0.0',
            'force_update' => false,
            'android_url' => '',
            'ios_url' => '',
            'message_ar' => 'يتوفر تحديث جديد للتطبيق. يرجى التحديث للمتابعة.',
            'message_en' => 'A new version of the app is available. Please update to continue.',
            'ticker_enabled' => true,
            'ticker_limit' => 15,
            'ticker_source' => 'all',
            'updated_at' => now(),
        ]);

        Schema::create('governorates', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->text('ar');
            $table->text('en');
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('districts', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('governorate_id', 64);
            $table->text('ar');
            $table->text('en');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('governorate_id')->references('id')->on('governorates')->onDelete('cascade');
            $table->index(['governorate_id', 'id'], 'districts_gov_idx');
        });

        Schema::create('contact_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('name', 120);
            $table->string('email', 160)->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('message');
            $table->text('image_url')->nullable();
            $table->string('status', 20)->default('open');
            $table->boolean('is_read')->default(false);
            $table->text('admin_reply')->nullable();
            $table->timestampTz('replied_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('set null');
            $table->index(['status', 'created_at'], 'idx_contact_messages_status_created_at');
            $table->index(['user_id', 'created_at'], 'idx_contact_messages_user_created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_messages');
        Schema::dropIfExists('districts');
        Schema::dropIfExists('governorates');
        Schema::dropIfExists('app_config');
        Schema::dropIfExists('donation_receipts');
        Schema::dropIfExists('donation_updates');
        Schema::dropIfExists('donation_cases');
        Schema::dropIfExists('content_documents');
        Schema::dropIfExists('request_followups');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('reports');
        Schema::dropIfExists('post_reactions');
    }
};
