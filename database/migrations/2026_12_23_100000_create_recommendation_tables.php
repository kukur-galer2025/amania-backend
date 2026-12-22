<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi algoritma rekomendasi & personalisasi:
 *  - content_views      : hitungan kunjungan halaman detail per hari (bahan skor popularitas).
 *  - item_associations  : aturan asosiasi hasil Apriori ("yang membeli A juga membeli B").
 *  - item_popularity    : skor popularitas dengan peluruhan waktu (half-life).
 *  - pengingat kursus   : penanda kapan peserta terakhir diingatkan + opsi berhenti berlangganan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('content_views')) {
            Schema::create('content_views', function (Blueprint $table) {
                $table->id();
                $table->string('type', 20);           // eproduct | course | event | article
                $table->unsignedBigInteger('item_id');
                $table->date('date');
                $table->unsignedInteger('views')->default(0);
                $table->unique(['type', 'item_id', 'date']);
                $table->index('date');
            });
        }

        if (!Schema::hasTable('item_associations')) {
            Schema::create('item_associations', function (Blueprint $table) {
                $table->id();
                $table->string('type_a', 20);
                $table->unsignedBigInteger('id_a');
                $table->string('type_b', 20);
                $table->unsignedBigInteger('id_b');
                $table->unsignedInteger('co_count');   // jumlah pembeli yang memiliki A dan B
                $table->decimal('support', 8, 5);      // P(A ∩ B)
                $table->decimal('confidence', 6, 4);   // P(B | A)
                $table->decimal('lift', 10, 3);        // confidence / P(B)
                $table->timestamp('computed_at')->nullable();
                $table->index(['type_a', 'id_a']);
            });
        }

        if (!Schema::hasTable('item_popularity')) {
            Schema::create('item_popularity', function (Blueprint $table) {
                $table->id();
                $table->string('type', 20);
                $table->unsignedBigInteger('item_id');
                $table->double('score')->default(0);
                $table->unsignedInteger('acquisitions_30d')->default(0); // pembelian/pendaftaran 30 hari
                $table->unsignedInteger('views_30d')->default(0);
                $table->timestamp('computed_at')->nullable();
                $table->unique(['type', 'item_id']);
            });
        }

        Schema::table('course_enrollments', function (Blueprint $table) {
            if (!Schema::hasColumn('course_enrollments', 'last_reminded_at')) {
                $table->timestamp('last_reminded_at')->nullable();
            }
            if (!Schema::hasColumn('course_enrollments', 'reminder_count')) {
                $table->unsignedTinyInteger('reminder_count')->default(0);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'course_reminders_opt_out')) {
                $table->boolean('course_reminders_opt_out')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_views');
        Schema::dropIfExists('item_associations');
        Schema::dropIfExists('item_popularity');

        Schema::table('course_enrollments', function (Blueprint $table) {
            foreach (['last_reminded_at', 'reminder_count'] as $col) {
                if (Schema::hasColumn('course_enrollments', $col)) $table->dropColumn($col);
            }
        });
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'course_reminders_opt_out')) $table->dropColumn('course_reminders_opt_out');
        });
    }
};
