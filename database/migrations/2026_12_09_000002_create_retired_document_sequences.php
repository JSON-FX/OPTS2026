<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retired_document_sequences', function (Blueprint $table) {
            $table->string('category', 3);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->primary(['category', 'year', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retired_document_sequences');
    }
};
