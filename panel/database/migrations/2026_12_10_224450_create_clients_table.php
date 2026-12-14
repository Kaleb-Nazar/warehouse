<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('engine', 20);
            $table->string('bucket')->unique();
            $table->unsignedBigInteger('quota_bytes');
            $table->unsignedInteger('max_versions')->default(10);
            $table->unsignedInteger('version_days')->default(90);
            $table->boolean('web_previews')->default(false); // copias ligeras WebP (decision #9)
            $table->string('status', 20)->default('active'); // active | blocked
            $table->string('access_key')->nullable();        // llave S3 propia del cliente (pendiente por motor)
            $table->unsignedBigInteger('used_bytes')->default(0);
            $table->timestamp('usage_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};
