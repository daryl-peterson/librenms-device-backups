<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dateTime('integrity_requested_at')->nullable()->index();
            $table->dateTime('integrity_checked_at')->nullable()->index();
            $table->boolean('integrity_passed')->nullable();
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dropIndex(['integrity_requested_at']);
            $table->dropIndex(['integrity_checked_at']);
            $table->dropColumn(['integrity_requested_at', 'integrity_checked_at', 'integrity_passed']);
        });
    }
};
