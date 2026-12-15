<?php

namespace App\Models;

use App\Concerns\HasSnowflakePrimary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VideoCommentReply extends Model
{
    use HasSnowflakePrimary;

    public $incrementing = false;

    protected $fillable = [
        'video_id',
        'comment_id',
        'parent_video_id',
        'comment_profile_id',
        'comment_ap_id',
        'comment_caption',
        'comment_has_media',
        'sticker_x',
        'sticker_y',
        'sticker_scale',
        'is_local',
        'is_verified',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'sticker_x' => 'float',
            'sticker_y' => 'float',
            'sticker_scale' => 'float',
            'comment_has_media' => 'boolean',
            'is_local' => 'boolean',
            'is_verified' => 'boolean',
            'notified_at' => 'datetime',
        ];
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class)->withTrashed();
    }

    public function parentVideo(): BelongsTo
    {
        return $this->belongsTo(Video::class, 'parent_video_id');
    }

    public function commentProfile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'comment_profile_id');
    }
}
