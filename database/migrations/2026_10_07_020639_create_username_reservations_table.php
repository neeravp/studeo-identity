<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Support\Tables;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = Tables::name('username_reservations');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique(Tables::indexName('username_reservations', ['username'], 'unique'));
            $table->string('reserved_by_user_id')->nullable();
            $table->timestamp('reserved_until')->index(Tables::indexName('username_reservations', ['reserved_until'], 'index'));
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::name('username_reservations'));
    }
};
