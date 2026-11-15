<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Только состояние веб-операции. Коды и товарный учёт остаются в Firebird.
        Schema::connection('mysql')->create('mark_divisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedInteger('markcode')->index();
            $table->unsignedInteger('active_markcode')->nullable()->unique();
            $table->string('parent_ki', 50);
            $table->string('gtin', 14);
            $table->unsignedInteger('original_quantity');
            $table->json('quantities');
            $table->string('stage', 24)->default('emitting')->index();
            $table->boolean('emission_started')->default(false);
            $table->string('order_id')->nullable();
            $table->json('children')->nullable();
            $table->unsignedInteger('batch_id')->nullable();
            $table->boolean('paused')->default(false);
            $table->text('error')->nullable();
            $table->string('created_by', 32);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists('mark_divisions');
    }
};
