<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Miners (design "Data model" > miners; Requirement 3).
 *
 * - user_id is the owner. RESTRICT: a user who owns miners cannot be deleted, so no miner and no
 *   audit entry ever loses its owner (ADR-10). SQLite enforces it because the connection turns
 *   foreign keys on (config/database.php, foreign_key_constraints).
 * - pool_url holds the canonical form only (App\Support\PoolUrl, through the Miner model mutator).
 * - (user_id, id) serves the owner's list, newest first, and its count (3.7, 3.9, NFR-7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('miners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('ip_address', 45);
            $table->string('pool_url', 255);
            $table->string('worker_name', 64);
            $table->timestamps();

            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('miners');
    }
};
