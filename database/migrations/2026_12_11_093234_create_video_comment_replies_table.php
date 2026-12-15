<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_comment_replies', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('video_id')->unique();
            $table->unsignedBigInteger('comment_id')->nullable()->index();
            $table->unsignedBigInteger('parent_video_id')->nullable()->index();
            $table->unsignedBigInteger('comment_profile_id')->nullable()->index();
            $table->string('comment_ap_id', 2048)->nullable();
            $table->text('comment_caption')->nullable();
            $table->boolean('comment_has_media')->default(false);
            $table->decimal('sticker_x', 5, 4)->default(0.5);
            $table->decimal('sticker_y', 5, 4)->default(0.3);
            $table->decimal('sticker_scale', 5, 4)->default(1);
            $table->boolean('is_local')->default(true);
            $table->boolean('is_verified')->default(true);
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->unsignedInteger('video_replies')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_comment_replies');

        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('video_replies');
        });
    }
};
