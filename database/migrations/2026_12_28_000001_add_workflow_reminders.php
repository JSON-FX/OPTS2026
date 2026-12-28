<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('reminder_days')->default(1);
        });

        // Keep delivery history independent of the inbox. Deleting an alert must not resend it.
        Schema::create('workflow_reminder_deliveries', function (Blueprint $table) {
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('target', 80);
            $table->timestamp('sent_at');
            $table->primary(['transaction_id', 'target', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_reminder_deliveries');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('reminder_days'));
    }
};
