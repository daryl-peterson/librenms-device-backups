<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'device_backups';

    public function up(): void {
        Schema::connection($this->getConnection())->create('device_backup_audit', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('result_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('username')->nullable();
            $table->dateTime('created_at');
            $table->string('action', 40);
            $table->string('old_tags')->nullable();
            $table->string('new_tags')->nullable();
            $table->unsignedBigInteger('previous_baseline_id')->nullable();
            $table->index(['device_id', 'id']);
        });
    }

    public function down(): void {
        Schema::connection($this->getConnection())->dropIfExists('device_backup_audit');
    }
};
