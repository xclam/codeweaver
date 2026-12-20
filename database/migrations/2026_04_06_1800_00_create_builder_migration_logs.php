<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('builder_migration_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('entity_uuid')->index();
            $table->string('entity_name');
            $table->string('operation_type', 32); // create | alter
            $table->string('migration_file');
            $table->json('operations')->nullable();
            $table->string('status', 32)->default('generated'); // generated | migrated | failed
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('builder_migration_logs');
    }
};
