<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->table('device_backup_runs', function (Blueprint $table): void {
            $table->string('change_alert_status', 24)->nullable();
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->table('device_backup_runs', function (Blueprint $table): void {
            $table->dropColumn('change_alert_status');
        });
    }
};
