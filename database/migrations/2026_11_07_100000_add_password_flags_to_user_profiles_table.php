<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Support\Tables;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = Tables::name('user_profiles');

        if (! Schema::hasTable($tableName)) {
            return;
        }

        if (! Schema::hasColumn($tableName, 'password_unchecked_at')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->timestamp('password_unchecked_at')->nullable()->after('suspended_at');
            });
        }

        if (! Schema::hasColumn($tableName, 'password_change_required_at')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->timestamp('password_change_required_at')->nullable()->after('password_unchecked_at');
            });
        }
    }

    public function down(): void
    {
        $tableName = Tables::name('user_profiles');

        foreach (['password_change_required_at', 'password_unchecked_at'] as $column) {
            if (Schema::hasColumn($tableName, $column)) {
                Schema::table($tableName, function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
