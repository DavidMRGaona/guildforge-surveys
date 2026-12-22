<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What finding and erasing a guest's data needs once their address is forgotten (surveys#183): a
 * keyed fingerprint of the address, kept from the closing until the guest is anonymized, and which
 * recipient sent a response, only on named surveys. A response says without a time that its person,
 * texts and files were taken away: responses keep no time at all (AnonymitySchemaTest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveys_recipients', function (Blueprint $table): void {
            $table->string('email_fingerprint', 64)->nullable()->index();
        });

        Schema::table('surveys_responses', function (Blueprint $table): void {
            // Only on named surveys, like user_id and guest_name
            $table->uuid('recipient_id')->nullable()->index();
            $table->boolean('person_removed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('surveys_responses', function (Blueprint $table): void {
            $table->dropIndex(['recipient_id']);
            $table->dropColumn(['recipient_id', 'person_removed']);
        });

        Schema::table('surveys_recipients', function (Blueprint $table): void {
            $table->dropIndex(['email_fingerprint']);
            $table->dropColumn('email_fingerprint');
        });
    }
};
