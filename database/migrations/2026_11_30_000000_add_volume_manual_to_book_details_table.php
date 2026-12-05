<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A volume number the user set by hand: a series sync never overwrites it with the
 * number its source lists the item's ISBN under, and the series page trusts it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_details', function (Blueprint $table) {
            $table->boolean('volume_manual')->default(false)->after('volume_sort');
        });
    }

    public function down(): void
    {
        Schema::table('book_details', function (Blueprint $table) {
            $table->dropColumn('volume_manual');
        });
    }
};
