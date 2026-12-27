<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_token', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('token');
            $t->timestamp('created_at');
        });
    }
};