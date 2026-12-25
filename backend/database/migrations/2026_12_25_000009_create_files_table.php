<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('warehouse_id')->nullable()->constrained();
            $table->string('related_type', 60);
            $table->unsignedBigInteger('related_id');
            $table->string('related_reference', 80)->nullable();
            $table->string('disk', 30);
            $table->string('original_name', 255);
            $table->string('stored_name', 255);
            $table->string('file_path', 500);
            $table->string('drive_file_id', 255)->nullable();
            $table->string('drive_folder_id', 255)->nullable();
            $table->string('drive_web_view_link', 500)->nullable();
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('notes', 255)->nullable();
            $table->foreignId('uploaded_by')->constrained('users');
            $table->foreignId('deleted_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'related_type', 'related_id']);
            $table->index(['company_id', 'warehouse_id']);
            $table->index(['drive_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('files');
    }
};
