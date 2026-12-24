<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::table('shift_snapshots',function(Blueprint $table){
            foreach(['overtime_start_time','overtime_end_time'] as $column) if(!Schema::hasColumn('shift_snapshots',$column))$table->time($column)->nullable();
        });
        Schema::table('shift_snapshots',function(Blueprint $table){
            $table->time('start_time')->nullable()->change();
            $table->time('end_time')->nullable()->change();
        });
        if(!Schema::hasColumn('attendance_events','pin_proof'))Schema::table('attendance_events',fn(Blueprint $table)=>$table->string('pin_proof',64)->nullable());
        if(!Schema::hasTable('mooding_webhook_inbox'))Schema::create('mooding_webhook_inbox',function(Blueprint $table){
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('event_type',80);
            $table->timestamp('processed_at')->nullable()->index();
            $table->timestamps();
        });
    }
    public function down(): void {}
};
