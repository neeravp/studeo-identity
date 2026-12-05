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
        $tableName = Tables::name('user_profiles');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            UserKey::foreignColumn($table, 'user_id', indexName: Tables::indexName('user_profiles', ['user_id'], 'foreign'));
            $table->unique('user_id', Tables::indexName('user_profiles', ['user_id'], 'unique'));
            $table->string('username')->unique(Tables::indexName('user_profiles', ['username'], 'unique'));
            $table->text('bio')->nullable();
            $table->string('avatar')->nullable();
            $table->string('phone')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamp('username_changed_at')->nullable();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('invitation_accepted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::name('user_profiles'));
    }
};
