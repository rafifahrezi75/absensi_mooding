<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('shift_snapshot_id')->nullable()->after('shift_id')
                ->constrained('shift_snapshots')->nullOnDelete();
            $table->foreignId('business_entity_id')->nullable()->after('entitasshelter_id')
                ->constrained('business_entities')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shift_snapshot_id');
            $table->dropConstrainedForeignId('business_entity_id');
        });
    }
};
