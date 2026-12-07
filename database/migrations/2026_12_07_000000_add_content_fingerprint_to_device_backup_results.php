<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->string('content_sha256', 64)->nullable();
            $table->index(['device_id', 'content_sha256']);
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dropIndex(['device_id', 'content_sha256']);
            $table->dropColumn('content_sha256');
        });
    }
};
