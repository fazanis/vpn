<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->integer('imbound')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('servers')->whereNull('imbound')->exists()) {
            throw new RuntimeException('Завершите настройку серверов перед откатом.');
        }
        Schema::table('servers', function (Blueprint $table) {
            $table->integer('imbound')->nullable(false)->change();
        });
    }
};
