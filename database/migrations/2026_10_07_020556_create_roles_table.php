<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Support\Tables;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = Tables::name('roles');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique(Tables::indexName('roles', ['slug'], 'unique'));
            $table->string('description')->nullable();
            $table->string('tier')->default('ordinary');
            $table->string('domain')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::name('roles'));
    }
};
