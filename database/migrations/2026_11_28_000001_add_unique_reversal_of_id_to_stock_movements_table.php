<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Satu pergerakan stok hanya boleh dibalik satu kali. Kolom boleh NULL (bukan pembalik),
     * dan nilai NULL tidak melanggar unique, sehingga hanya baris pembalik yang dibatasi.
     */
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->unique('reversal_of_id', 'stock_movements_reversal_of_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropUnique('stock_movements_reversal_of_id_unique');
        });
    }
};
