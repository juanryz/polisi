<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregat harian (WIB) pemakaian token AI dari respons sukses yang membawa `usage` valid.
     */
    public function up(): void
    {
        Schema::create('ai_token_harian', function (Blueprint $table) {
            $table->date('tanggal');
            $table->string('provider', 50);
            $table->string('model', 120);
            $table->unsignedInteger('panggilan')->default(0);
            $table->unsignedBigInteger('token_masuk')->default(0);
            $table->unsignedBigInteger('token_keluar')->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->primary(['tanggal', 'provider', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_token_harian');
    }
};
