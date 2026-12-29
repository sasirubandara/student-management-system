<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table): void {
            $table->index(['deleted_at', 'status', 'id'], 'students_live_status_id_idx');
        });

        Schema::table('teachers', function (Blueprint $table): void {
            $table->index(['deleted_at', 'status', 'id'], 'teachers_live_status_id_idx');
        });

        Schema::table('academic_classes', function (Blueprint $table): void {
            $table->index(['deleted_at', 'status', 'id'], 'classes_live_status_id_idx');
        });

        Schema::table('subjects', function (Blueprint $table): void {
            $table->index(['deleted_at', 'status', 'id'], 'subjects_live_status_id_idx');
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->index(['attendance_date', 'id'], 'attendance_sessions_date_id_idx');
        });

        Schema::table('student_attendances', function (Blueprint $table): void {
            $table->index(['attendance_session_id', 'status'], 'attendance_records_session_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('student_attendances', function (Blueprint $table): void {
            $table->dropIndex('attendance_records_session_status_idx');
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->dropIndex('attendance_sessions_date_id_idx');
        });

        Schema::table('subjects', function (Blueprint $table): void {
            $table->dropIndex('subjects_live_status_id_idx');
        });

        Schema::table('academic_classes', function (Blueprint $table): void {
            $table->dropIndex('classes_live_status_id_idx');
        });

        Schema::table('teachers', function (Blueprint $table): void {
            $table->dropIndex('teachers_live_status_id_idx');
        });

        Schema::table('students', function (Blueprint $table): void {
            $table->dropIndex('students_live_status_id_idx');
        });
    }
};
