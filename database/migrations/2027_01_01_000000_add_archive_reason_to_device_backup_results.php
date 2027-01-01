<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->string('archive_reason')->nullable();
            $table->dateTime('configuration_changed_at')->nullable();
            $table->index(['device_id', 'configuration_changed_at'], 'backup_device_changes');
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dropIndex('backup_device_changes');
            $table->dropColumn(['archive_reason', 'configuration_changed_at']);
        });
    }
};
