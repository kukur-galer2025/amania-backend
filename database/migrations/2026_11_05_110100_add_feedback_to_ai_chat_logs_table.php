<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_chat_logs', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique()->after('id');          // ID publik per jawaban (untuk feedback)
            $table->tinyInteger('feedback')->nullable()->index();            // 1 = 👍, -1 = 👎
            $table->string('feedback_comment', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_chat_logs', function (Blueprint $table) {
            $table->dropColumn(['uuid', 'feedback', 'feedback_comment']);
        });
    }
};
