<?php

declare(strict_types=1);

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Imagen propia para las pantallas de acceso.
 *
 * Sin ella se sigue viendo la ilustración que trae el panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('login_image_path')->nullable()->after('favicon_path');
        });

        // La configuración se cachea en crudo, con las columnas que tenía.
        Cache::forget(Setting::CACHE_KEY);
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn('login_image_path');
        });

        Cache::forget(Setting::CACHE_KEY);
    }
};
