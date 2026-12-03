<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('contract_document_versions', function (Blueprint $table) {
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reviewed_drive_version')->nullable();
            $table->string('reviewed_docs_revision_id')->nullable();
            $table->timestamp('reviewed_drive_modified_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('contract_document_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['reviewed_at', 'reviewed_drive_version', 'reviewed_docs_revision_id', 'reviewed_drive_modified_at']);
        });
    }
};
