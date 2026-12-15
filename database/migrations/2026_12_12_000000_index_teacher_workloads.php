<?php

use App\Support\MongoIndexes;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        MongoIndexes::ensure();
    }

    public function down(): void {}
};
