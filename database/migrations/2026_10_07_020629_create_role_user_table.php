<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Support\UserKey;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = Tables::name('role_user');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            UserKey::foreignColumn($table, 'user_id', indexName: Tables::indexName('role_user', ['user_id'], 'foreign'));
            $table->foreignId('role_id')->constrained(Tables::name('roles'), indexName: Tables::indexName('role_user', ['role_id'], 'foreign'))->cascadeOnDelete();
            $table->unique(['user_id', 'role_id'], Tables::indexName('role_user', ['user_id', 'role_id'], 'unique'));
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::name('role_user'));
    }
};
