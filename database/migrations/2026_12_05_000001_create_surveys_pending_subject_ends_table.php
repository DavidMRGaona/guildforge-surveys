<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A subject whose module announced its end while the queued end notice has not been handled
 * yet. Until it is (or a day goes by), the subject counts as not ended for its end survey, so
 * what its organizers prepare or choose meanwhile goes out as its type says (surveys#160).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surveys_pending_subject_ends', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('subject_type');
            $table->string('subject_id');
            $table->timestamps();
            $table->unique(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('surveys_pending_subject_ends');
    }
};
