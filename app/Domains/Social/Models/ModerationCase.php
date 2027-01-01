<?php

namespace App\Domains\Social\Models;

use Illuminate\Database\Eloquent\Model;

class ModerationCase extends Model
{
    public const TYPES = ['card' => '文章', 'comment' => '留言或回覆'];
    public const REPORTS = ['ad' => '廣告', 'fraud' => '詐騙', 'gambling' => '博弈', 'flood' => '洗版', 'other' => '其他'];
    public const REASONS = self::REPORTS + ['legit' => '正常內容', 'mistake' => '誤判', 'insufficient' => '證據不足'];
    public const STATES = [
        'normal' => '無處置', 'open' => '收到檢舉', 'held' => '防廣告待審', 'cleared' => '已核准',
        'hidden' => '已隱藏', 'cancelled' => '已取消投稿', 'rejected' => '已拒絕',
    ];
    public const RESTRICTED = ['held', 'hidden', 'cancelled', 'rejected'];
    public const ACTIONS = [
        'approve' => '核准或結案', 'reject' => '拒絕待審', 'hide' => '隱藏廣告',
        'cancel' => '取消待審投稿', 'suspend' => '暫停發言 24 小時並隱藏',
    ];
    public const APPEALS = ['mistake' => '誤判為廣告', 'technical' => '技術討論', 'context' => '請複核上下文'];

    protected $table = 'social_moderation_cases';
    protected $fillable = ['kind', 'target_id', 'state', 'action_id', 'signals'];
    protected $attributes = ['state' => 'open', 'revision' => 1];
    protected $casts = ['signals' => 'array'];

    protected static function booted(): void
    {
        static::updating(function (self $case) {
            // Invalidates stale previews even after undo returns to the same state.
            ++$case->revision;
        });
    }

    public static function keyFor(Cards|Comments $target): array
    {
        return ['kind' => $target instanceof Cards ? 'card' : 'comment', 'target_id' => $target->getKey()];
    }
}
