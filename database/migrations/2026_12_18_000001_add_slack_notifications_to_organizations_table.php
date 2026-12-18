<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('security_notification_channel')->nullable()->after('security_notifications_enabled');
            $table->text('security_slack_webhook_url')->nullable()->after('security_notification_channel');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['security_notification_channel', 'security_slack_webhook_url']);
        });
    }
};
