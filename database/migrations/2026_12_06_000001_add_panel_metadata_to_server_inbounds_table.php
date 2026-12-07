<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_inbounds', function (Blueprint $table) {
            $table->unsignedBigInteger('panel_inbound_id')->nullable();
            $table->text('panel_remark')->nullable();
            $table->index(['server_id', 'panel_inbound_id']);
        });
    }

    public function down(): void
    {
        Schema::table('server_inbounds', function (Blueprint $table) {
            $table->dropIndex(['server_id', 'panel_inbound_id']);
            $table->dropColumn(['panel_inbound_id', 'panel_remark']);
        });
    }
};
