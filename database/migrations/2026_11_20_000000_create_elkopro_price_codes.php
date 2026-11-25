<?php

use App\Services\Elkopro\ProductCodes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('mysql')->create(ProductCodes::TABLE, function (Blueprint $table) {
            $table->unsignedInteger('goodscode')->primary();
            $table->unsignedInteger('number')->unique();
            $table->char('description_hash', 64);
            $table->text('partner_id')->nullable();
        });
        foreach (array_chunk(ProductCodes::initialRows(), 250) as $rows) {
            DB::connection('mysql')->table(ProductCodes::TABLE)->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists(ProductCodes::TABLE);
    }
};
