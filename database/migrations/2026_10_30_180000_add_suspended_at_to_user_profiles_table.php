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

        if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'suspended_at')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('invitation_accepted_at');
        });
    }

    public function down(): void
    {
        $tableName = Tables::name('user_profiles');

        if (Schema::hasColumn($tableName, 'suspended_at')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('suspended_at');
            });
        }
    }
};
