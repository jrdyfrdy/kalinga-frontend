<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** An SOS without a position used to be saved with made-up coordinates. */
    public function up(): void
    {
        Schema::table('incidents', fn (Blueprint $table) => $table->string('latlng')->nullable()->change());
    }

    public function down(): void
    {
        DB::table('incidents')->whereNull('latlng')->update(['latlng' => '14.599512,120.984222']);
        Schema::table('incidents', fn (Blueprint $table) => $table->string('latlng')->nullable(false)->change());
    }
};
