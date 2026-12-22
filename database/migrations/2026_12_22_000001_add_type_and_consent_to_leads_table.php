<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('type', 30)->default('request')->after('id');
            $table->string('context')->nullable()->after('question');
            $table->timestamp('consent_at')->nullable()->after('source');
            $table->text('question')->nullable()->change();
            $table->index('type');
        });

        DB::table('leads')->where('source', 'chat_faq')->update(['type' => 'question']);
    }

    public function down(): void
    {
        DB::table('leads')->whereNull('question')->update(['question' => '']);

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn(['type', 'context', 'consent_at']);
            $table->text('question')->nullable(false)->change();
        });
    }
};
