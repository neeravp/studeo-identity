<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Support\Tables;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = Tables::name('role_ability');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained(Tables::name('roles'), indexName: Tables::indexName('role_ability', ['role_id'], 'foreign'))->cascadeOnDelete();
            $table->string('ability', 255);
            $table->timestamps();
            $table->unique(['role_id', 'ability'], Tables::indexName('role_ability', ['role_id', 'ability'], 'unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::name('role_ability'));
    }
};
