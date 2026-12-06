<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_drafts', function (Blueprint $t) {
            $t->id();
            $t->string('draftable_type', 191);
            $t->unsignedBigInteger('draftable_id');
            $t->string('external_id', 191)->nullable();
            $t->json('generated')->nullable();
            $t->json('data')->nullable();
            $t->json('edited_fields')->nullable();
            $t->json('regenerated_fields')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamps();
            $t->index(['draftable_type', 'draftable_id', 'status'], 'content_drafts_draftable_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_drafts');
    }
};
