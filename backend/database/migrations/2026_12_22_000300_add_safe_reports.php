<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $table) {
            // "safe" or "false_alarm". Empty unless the patient says so and has not taken it back.
            $table->string('safe_report', 20)->nullable();
            $table->text('safe_report_note')->nullable();
            $table->timestamp('safe_reported_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('incidents', fn (Blueprint $table) => $table
            ->dropColumn(['safe_report', 'safe_report_note', 'safe_reported_at']));
    }
};
