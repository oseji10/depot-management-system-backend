<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The van salesman mobile app: the APK versions shared, who downloaded it, the phones it is on, and notifications sent to it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('van_app_releases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('version', 20);
            $t->text('notes')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name')->nullable();
            $t->unsignedBigInteger('file_size')->nullable();
            $t->string('external_url', 500)->nullable(); // or a link to the APK kept elsewhere (e.g. Expo's build page)
            $t->boolean('is_current')->default(false);
            $t->unsignedInteger('downloads')->default(0);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('van_app_downloads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->foreignId('van_app_release_id')->constrained()->cascadeOnDelete();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('van_app_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('device_id', 100);
            $t->string('device_name', 120)->nullable();
            $t->string('model', 120)->nullable();
            $t->string('os_version', 40)->nullable();
            $t->string('app_version', 20)->nullable();
            $t->string('push_token', 255)->nullable();
            $t->timestamp('first_seen_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'device_id']);
        });

        Schema::create('van_app_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('title', 120);
            $t->text('body');
            $t->string('audience', 20)->default('all'); // all van salesmen, or the ones picked
            $t->unsignedInteger('pushed')->default(0);
            $t->unsignedInteger('push_failed')->default(0);
            $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('van_app_message_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('van_app_message_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamp('pushed_at')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->unique(['van_app_message_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('van_app_message_recipients');
        Schema::dropIfExists('van_app_messages');
        Schema::dropIfExists('van_app_devices');
        Schema::dropIfExists('van_app_downloads');
        Schema::dropIfExists('van_app_releases');
    }
};
