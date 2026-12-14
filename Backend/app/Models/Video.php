<?php

namespace App\Models;

use App\Support\MediaUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Video extends Model
{
    use SoftDeletes;

    protected $table = 'video';

    protected $fillable = [
        'title',
        'category_id',
        'topic_id',
        'speaker',
        'speaker_title',
        'speaker_org',
        'brief_intro',
        'text_key_points',
        'source_type',
        'video_url',
        'oss_path',
        'oss_upload_id',
        'cover_url',
        'duration',
        'file_size',
        'transcode_status',
        'sort_order',
        'status',
        'created_by',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * 对外播放地址（CDN）
     *
     * 库里 video_url 兼容两种历史形态：OSS 完整地址、上传后回填的 Object Key；
     * 未回填 video_url 时按 oss_path 兜底，最终一律经 MediaUrl 转成 CDN 地址。
     */
    public function playUrl(): string
    {
        $source = blank($this->video_url) ? $this->oss_path : $this->video_url;

        return MediaUrl::cdnUrl($source);
    }

    /**
     * 对外封面地址（CDN）
     */
    public function coverUrl(): string
    {
        return MediaUrl::cdnUrl($this->cover_url);
    }

    public function topic()
    {
        return $this->belongsTo(Topic::class, 'topic_id');
    }

    public function creator()
    {
        return $this->belongsTo(AdminUser::class, 'created_by');
    }

    public function videoQuestions()
    {
        return $this->hasMany(VideoQuestion::class, 'video_id');
    }

    public function shareLinks()
    {
        return $this->hasMany(VideoShareLink::class, 'video_id');
    }

    public function examRecords()
    {
        return $this->hasMany(ExamRecord::class, 'video_id');
    }
}
