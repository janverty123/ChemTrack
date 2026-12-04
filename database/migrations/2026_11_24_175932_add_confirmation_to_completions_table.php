<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null for completions ChemTrack observed itself; `student_confirmed` when only the student's word records it.
        Schema::table('completions', function (Blueprint $table) {
            $table->string('confirmation', 32)->nullable()->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('completions', function (Blueprint $table) {
            $table->dropColumn('confirmation');
        });
    }
};
