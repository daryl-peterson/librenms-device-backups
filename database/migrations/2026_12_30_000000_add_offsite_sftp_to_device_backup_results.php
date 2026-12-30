<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dateTime('sftp_due_at')->nullable()->index();
            $table->dateTime('sftp_uploaded_at')->nullable();
            $table->unsignedInteger('sftp_attempts')->default(0);
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dropIndex(['sftp_due_at']);
            $table->dropColumn(['sftp_due_at', 'sftp_uploaded_at', 'sftp_attempts']);
        });
    }
};
