<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_subject', function (Blueprint $table): void {
            $table->unsignedTinyInteger('report_group')->default(1)->after('coefficient');
        });
    }

    public function down(): void
    {
        Schema::table('class_subject', function (Blueprint $table): void {
            $table->dropColumn('report_group');
        });
    }
};
