<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procurements', function (Blueprint $table) {
            $table->string('epa_status', 16)->nullable();
        });
        Schema::table('planning_local_receipts', function (Blueprint $table) {
            $table->unsignedInteger('epa_revision')->default(0);
            $table->char('pr_digest', 64)->nullable();
        });
        Schema::create('planning_epa_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained('planning_local_receipts')->restrictOnDelete();
            $table->string('operation', 12);
            $table->unsignedInteger('revision');
            $table->char('payload_hash', 64);
            $table->json('evidence');
            $table->timestamp('created_at');
            $table->unique(['receipt_id', 'operation', 'revision']);
        });
        Schema::table('action_taken', function (Blueprint $table) {
            $table->string('epa_stage', 20)->default('unclassified');
        });
        DB::table('action_taken')->whereIn('description', ['Creation of Purchase Request', 'For BAC Meeting (Mode of Procurement)', 'For Canvassing'])
            ->update(['epa_stage' => 'pre_award']);
        DB::table('action_taken')->whereIn('description', ['For Award', "For Mayor's Approval (NOA of Summary of Price Quotation)", 'Creation of Purchase Order', 'Creation of Voucher', 'For Obligation Request', 'For Supplier Signature', 'Waiting For Delivery', 'To Complete P.O', 'For Journal Entry Voucher', 'For Preparation of Check with Signature', "Check for Mayor's Signature", 'For Disbursement and Completion of Voucher'])
            ->update(['epa_stage' => 'award_or_later']);
    }

    public function down(): void
    {
        Schema::dropIfExists('planning_epa_events');
        Schema::table('planning_local_receipts', fn (Blueprint $table) => $table->dropColumn(['epa_revision', 'pr_digest']));
        Schema::table('procurements', fn (Blueprint $table) => $table->dropColumn('epa_status'));
        Schema::table('action_taken', fn (Blueprint $table) => $table->dropColumn('epa_stage'));
    }
};
