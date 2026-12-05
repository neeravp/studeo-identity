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
        $tableName = Tables::name('pending_email_changes');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            UserKey::foreignColumn($table, 'user_id', indexName: Tables::indexName('pending_email_changes', ['user_id'], 'foreign'));
            $table->index('user_id', Tables::indexName('pending_email_changes', ['user_id'], 'index'));
            $table->string('new_email');
            $table->string('old_email');
            $table->timestamp('requested_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('apply_after')->nullable();
            $table->timestamp('applied_at')->nullable()->index(Tables::indexName('pending_email_changes', ['applied_at'], 'index'));
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::name('pending_email_changes'));
    }
};
