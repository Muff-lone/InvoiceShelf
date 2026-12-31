<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_CUSTOM2_INTRO = 'Fakturujeme Vám následující položky';

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            if (! Schema::hasColumn('invoices', 'intro_text')) {
                $table->text('intro_text')->nullable()->after('notes');
            }
        });

        Schema::table('recurring_invoices', function (Blueprint $table): void {
            if (! Schema::hasColumn('recurring_invoices', 'intro_text')) {
                $table->text('intro_text')->nullable()->after('notes');
            }
        });

        // Keep the existing heading on invoices already using custom2.
        DB::table('invoices')
            ->where('template_name', 'custom2')
            ->whereNull('intro_text')
            ->update(['intro_text' => self::DEFAULT_CUSTOM2_INTRO]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            if (Schema::hasColumn('invoices', 'intro_text')) {
                $table->dropColumn('intro_text');
            }
        });

        Schema::table('recurring_invoices', function (Blueprint $table): void {
            if (Schema::hasColumn('recurring_invoices', 'intro_text')) {
                $table->dropColumn('intro_text');
            }
        });
    }
};
