<?php

use App\Services\LeadMerger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One mobile number, one lead.
 *
 * Duplicates that already exist (mostly twin leads from a WhatsApp webhook
 * delivered twice in the same second) are merged first, keeping all the work
 * done on either copy, then the plain index is replaced with a unique one.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(LeadMerger::class)->mergeAll();

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['mobile']);
            $table->unique('mobile');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique(['mobile']);
            $table->index('mobile');
        });
    }
};
