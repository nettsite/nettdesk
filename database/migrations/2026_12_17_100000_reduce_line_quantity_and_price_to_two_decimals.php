<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quantity and unit price columns that move from four decimals to two.
     *
     * @var array<string, array<int, string>>
     */
    private const COLUMNS = [
        'document_lines' => ['quantity', 'unit_price', 'foreign_unit_price'],
        'recurring_invoice_lines' => ['quantity', 'unit_price'],
    ];

    public function up(): void
    {
        // Lines on issued documents are immutable and line_total is stored, so
        // silently rounding a sub-cent value here would leave it disagreeing
        // with its own line_total. Stop and let a human decide instead.
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $count = DB::table($table)->whereRaw("{$column} <> ROUND({$column}, 2)")->count();

                if ($count > 0) {
                    throw new RuntimeException("Cannot reduce {$table}.{$column} to two decimals: {$count} row(s) hold a value with more than two decimals. Review them first.");
                }
            }
        }

        // SQLite doesn't enforce decimal precision, and rebuilding document_lines there
        // breaks the postings view that reads it. Only MySQL/MariaDB need the change.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('document_lines', function (Blueprint $table) {
            $table->decimal('quantity', 10, 2)->default(1)->change();
            $table->decimal('unit_price', 15, 2)->change();
            $table->decimal('foreign_unit_price', 15, 2)->nullable()->change();
        });

        Schema::table('recurring_invoice_lines', function (Blueprint $table) {
            $table->decimal('quantity', 10, 2)->default(1)->change();
            $table->decimal('unit_price', 10, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('document_lines', function (Blueprint $table) {
            $table->decimal('quantity', 10, 4)->default(1)->change();
            $table->decimal('unit_price', 15, 4)->change();
            $table->decimal('foreign_unit_price', 15, 4)->nullable()->change();
        });

        Schema::table('recurring_invoice_lines', function (Blueprint $table) {
            $table->decimal('quantity', 10, 4)->default(1)->change();
            $table->decimal('unit_price', 10, 4)->default(0)->change();
        });
    }
};
