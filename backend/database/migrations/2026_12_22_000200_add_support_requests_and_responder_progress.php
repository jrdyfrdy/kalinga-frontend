<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $table) {
            // The latest call for more responders. How many are still missing is worked out from responders_required.
            $table->timestamp('support_requested_at')->nullable();
            $table->text('support_note')->nullable();
        });

        Schema::table('incident_responder_assignments', function (Blueprint $table) {
            // Tells someone who left apart from someone whose incident was cancelled.
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('last_contact_at')->nullable();
            // When admins were told that this responder has gone silent. Empty while in contact.
            $table->timestamp('contact_alerted_at')->nullable();
        });

        $this->splitStageFromSupport();
    }

    public function down(): void
    {
        Schema::table('incident_responder_assignments', fn (Blueprint $table) => $table
            ->dropColumn(['withdrawn_at', 'last_contact_at', 'contact_alerted_at']));
        Schema::table('incidents', fn (Blueprint $table) => $table
            ->dropColumn(['support_requested_at', 'support_note']));
    }

    /**
     * "Needs support" used to overwrite the stage, and transporting was saved as en route on the
     * responder. Open incidents get a real stage and progress; closed ones keep their history.
     */
    private function splitStageFromSupport(): void
    {
        DB::table('incidents')->where('status', 'hospital_transfer')->update(['status' => 'transporting']);

        DB::table('incident_responder_assignments as a')
            ->where('a.status', 'en_route')
            ->whereExists(fn ($query) => $query->from('incidents as i')
                ->whereColumn('i.id', 'a.incident_id')
                ->where('i.status', 'transporting'))
            ->whereExists(fn ($query) => $query->from('incident_status_updates as u')
                ->whereColumn('u.incident_id', 'a.incident_id')
                ->whereColumn('u.user_id', 'a.responder_id')
                ->whereIn('u.status', ['transporting', 'hospital_transfer']))
            ->update(['status' => 'transporting']);

        $needingSupport = DB::table('incidents')->where('status', 'needs_support')->get(['id', 'updated_at']);
        foreach ($needingSupport as $incident) {
            $progress = DB::table('incident_responder_assignments')
                ->where('incident_id', $incident->id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->pluck('status');

            DB::table('incidents')->where('id', $incident->id)->update([
                'status' => match (true) {
                    $progress->contains('on_scene') => 'on_scene',
                    $progress->contains('en_route') => 'en_route',
                    $progress->isNotEmpty() => 'acknowledged',
                    default => 'reported',
                },
                'support_requested_at' => $progress->isNotEmpty() ? $incident->updated_at : null,
            ]);
        }
    }
};
