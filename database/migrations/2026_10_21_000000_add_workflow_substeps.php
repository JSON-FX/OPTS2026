<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_substeps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_step_id')->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('step_order');
            $table->unsignedInteger('expected_days');
            $table->foreignId('action_taken_id')->nullable()->constrained('action_taken')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workflow_step_id', 'step_order']);
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('current_substep_id')->nullable()->constrained('workflow_substeps')->restrictOnDelete();
            $table->timestamp('parent_started_at')->nullable();
        });
        Schema::table('transaction_actions', function (Blueprint $table) {
            $table->foreignId('workflow_substep_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('parent_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transaction_actions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_substep_id');
            $table->dropColumn('parent_started_at');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_substep_id');
            $table->dropColumn('parent_started_at');
        });
        Schema::dropIfExists('workflow_substeps');
    }
};
