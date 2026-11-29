<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('examinations', function (Blueprint $table): void {
            $table->foreignId('academic_term_id')
                ->nullable()
                ->constrained('academic_terms')
                ->restrictOnDelete();

            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();

            $table->index(
                ['academic_term_id', 'exam_date', 'start_time', 'end_time'],
                'examinations_term_date_time_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('examinations', function (Blueprint $table): void {
            $table->dropIndex('examinations_term_date_time_index');

            $table->dropConstrainedForeignId('academic_term_id');

            $table->dropColumn(['start_time', 'end_time']);
        });
    }
};
