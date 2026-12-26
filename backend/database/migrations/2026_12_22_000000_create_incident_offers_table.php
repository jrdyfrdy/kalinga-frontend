<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incident_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignId('responder_id')->constrained('users')->cascadeOnDelete();
            // The admin who chose this responder. Empty when the server did.
            $table->foreignId('offered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['incident_id', 'status']);
        });

        // A responder is asked about one incident at a time.
        DB::statement("CREATE UNIQUE INDEX incident_offers_one_pending ON incident_offers (responder_id) WHERE status = 'pending'");

        Schema::table('incidents', function (Blueprint $table) {
            // When admins were last told that nobody can take this incident.
            $table->timestamp('dispatch_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_offers');
        Schema::table('incidents', fn (Blueprint $table) => $table->dropColumn('dispatch_alerted_at'));
    }
};
