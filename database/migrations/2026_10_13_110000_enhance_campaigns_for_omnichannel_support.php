<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->unsignedBigInteger('channel_connection_id')->nullable()->change();
            $table->boolean('is_omnichannel')->default(false)->after('channel_connection_id');
            $table->json('target_channels')->nullable()->after('is_omnichannel');
        });

        Schema::table('campaign_dispatches', function (Blueprint $table) {
            $table->foreignId('channel_connection_id')->nullable()->after('campaign_id')->constrained('channel_connections')->nullOnDelete();
            $table->string('channel_type')->nullable()->after('channel_connection_id');
            $table->index(['campaign_id', 'channel_type'], 'idx_cd_campaign_channel');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_dispatches', function (Blueprint $table) {
            $table->dropForeign(['channel_connection_id']);
            $table->dropColumn(['channel_connection_id', 'channel_type']);
            $table->dropIndex('idx_cd_campaign_channel');
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['is_omnichannel', 'target_channels']);
            $table->unsignedBigInteger('channel_connection_id')->nullable(false)->change();
        });
    }
};
