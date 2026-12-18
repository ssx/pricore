<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dist_archives', function (Blueprint $table) {
            // Set only for archives downloaded from a mirror without credentials,
            // which any organization may reuse instead of downloading again.
            $table->string('upstream_url', 2048)->nullable()->after('path');

            // Archives of mirrored packages are shared between organizations, so
            // a file is only deleted once no row in any organization points at it.
            $table->index('path');
            $table->index('source_reference');
        });

        Schema::table('package_versions', function (Blueprint $table) {
            $table->index('dist_path');
        });
    }

    public function down(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            $table->dropIndex(['dist_path']);
        });

        Schema::table('dist_archives', function (Blueprint $table) {
            $table->dropIndex(['source_reference']);
            $table->dropIndex(['path']);
            $table->dropColumn('upstream_url');
        });
    }
};
