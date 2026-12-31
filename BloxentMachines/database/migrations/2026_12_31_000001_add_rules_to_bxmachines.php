<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('ext_bxmachines_machines', 'rules') || Schema::table('ext_bxmachines_machines', fn (Blueprint $table) => $table->json('rules')->nullable());
    }

    public function down(): void
    {
        Schema::hasColumn('ext_bxmachines_machines', 'rules') && Schema::table('ext_bxmachines_machines', fn (Blueprint $table) => $table->dropColumn('rules'));
    }
};
