<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The amount a `payment_for` link allocates from the payment to the
     * invoice. Null on every row written before overpayments were supported:
     * those payments were always fully allocated, so they hold no credit.
     */
    public function up(): void
    {
        Schema::table('document_relationships', function (Blueprint $table) {
            $table->decimal('amount', 15, 2)->nullable()->after('relationship_type');
        });
    }
};
