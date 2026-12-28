<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('reference_number', 100)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('transactions')->whereRaw('length(reference_number) > 50')->exists()) {
            throw new RuntimeException('Issued document references exceed the previous 50-character limit.');
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->string('reference_number', 50)->change();
        });
    }
};
