<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('builder_compilations', function (Blueprint $table) {
            $table->id();
            $table->uuid('entity_uuid')->index();
            $table->string('schema_hash', 64);
            $table->string('layout_hash', 64);
            $table->string('compiler_hash', 64);
            $table->string('generated_code_hash', 64);
            $table->json('files')->nullable();
            $table->timestamp('compiled_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_compilations');
    }
};
