<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 新增视频接口的分类改为非必填，video.category_id 相应改为可空。
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE `video` MODIFY `category_id` INT UNSIGNED NULL COMMENT \'分类ID，关联category表（可空）\'');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE `video` MODIFY `category_id` INT UNSIGNED NOT NULL COMMENT \'分类ID，关联category表\'');
    }
};
