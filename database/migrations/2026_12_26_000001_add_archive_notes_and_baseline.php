<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->text('archive_notes')->nullable();
            $table->unsignedBigInteger('baseline_device_id')->nullable()->unique();
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->table('device_backup_results', function (Blueprint $table): void {
            $table->dropUnique(['baseline_device_id']);
            $table->dropColumn(['archive_notes', 'baseline_device_id']);
        });
    }
};
