<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('get_odoo_document_templates', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->text('html');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('get_odoo_document_templates');
    }
};
