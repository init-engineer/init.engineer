<?php

namespace App\Domains\Social\Models;

use App\Domains\Social\Models\Traits\Attribute\CardsAttribute;
use App\Domains\Social\Models\Traits\Method\CardsMethod;
use App\Domains\Social\Models\Traits\Relationship\CardsRelationship;
use App\Domains\Social\Models\Traits\Scope\CardsScope;
use App\Domains\Social\Notifications\Frontend\PublishNotification;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Models\Traits\Config;
use App\Models\Traits\Picture;
use App\Models\Traits\Uuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;

/**
 * Class Cards.
 */
class Cards extends Model
{
    use Notifiable,
        SoftDeletes,
        CardsAttribute,
        CardsMethod,
        CardsRelationship,
        CardsScope,
        Config,
        Picture,
        Uuid {
            Picture::getPicture as private legacyPicture;
        }

    public function adText(): ?string
    {
        $selection = $this->config['ads'] ?? [];
        $ad = $selection['data'] ?? [];

        return ($selection['result'] ?? false) === true
            && in_array($ad['type'] ?? null, [Ads::TYPE_CONTENT, Ads::TYPE_ALL], true)
            && is_string($ad['content'] ?? null) ? $ad['content'] : null;
    }

    /** The original picture is immutable. Only a server-generated revision may override it. */
    public function displayImagePath(): string
    {
        $revision = $this->config['display_image'] ?? null;
        if (($this->config['type'] ?? null) === 'article' && is_string($revision)
            && preg_match('~^private/cards/images/[a-zA-Z0-9]{64}\.jpeg$~D', $revision)) {
            return $revision;
        }

        return $this->picture['local'] ?? '';
    }

    public function hasSamePublicationAs(self $other): bool
    {
        return $this->content === $other->content && $this->picture === $other->picture
            && $this->displayImagePath() === $other->displayImagePath() && $this->adText() === $other->adText();
    }

    public function getPicture(): string
    {
        $local = $this->displayImagePath();
        if (str_starts_with($local, 'private/cards/')) {
            return route('frontend.social.cards.media', [$this->id, basename($local)]);
        }

        return $this->legacyPicture();
    }

    public function pictureStoragePath(): string
    {
        $local = $this->displayImagePath();

        return str_starts_with($local, 'private/cards/')
            ? $local : str_replace(appUrl().'/storage', 'public', $this->getPicture());
    }

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'social_cards';

    protected static function booted(): void
    {
        // Applies to route binding, home, crowd review, Livewire and scheduled queries.
        static::addGlobalScope('moderation', fn ($query) => ModerationGate::unrestricted($query));
    }

    /**
     * Indicates if the model should be timestamped.
     *
     * @var bool
     */
    public $timestamps = true;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'model_type',
        'model_id',
        'content',
        'config',
        'picture',
        'active',
        'blockade',
        'blockade_by',
        'blockade_remarks',
        'blockade_at',
        'ip_address',
        'user_agent',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'blockade_at' => 'datetime',
        'config' => 'json',
        'picture' => 'json',
        'active' => 'boolean',
        'blockade' => 'boolean',
    ];

    /**
     * The model's default values for attributes.
     *
     * // 圖片位址資訊
     * picture => {
     *      // Local 位址
     *      "local": null,
     *      // 雲端位址
     *      "storage": null,
     *      // Imgur 網址
     *      "imgur": null,
     * }
     *
     * @var array
     */
    protected $attributes = [
        'config' => '{}',
        'picture' => '{
            "local": null,
            "storage": null,
            "imgur": null
        }',
    ];

    /**
     * The attributes that should be mutated to dates.
     *
     * @var array
     */
    /**
     * Send the publish notification.
     *
     * @return void
     */
    public function sendPublishNotification(): void
    {
        $delivery = app(CardDelivery::class);
        $current = $delivery->eligible($this->id, Platform::ACTION_PUBLISH);
        if ($current && $delivery->claim($current, null, 'approval')) {
            $current = $delivery->eligible($this->id, Platform::ACTION_PUBLISH);
            if ($current?->model && $current->model->canSubmitContent()) {
                try {
                    $current->notify(new PublishNotification($current->model, $current));
                } catch (\Throwable $exception) {
                    // Approval is committed. Keep the claim even if delivery is uncertain,
                    // and let the caller continue scheduling the platform jobs.
                    Log::error('Approval email failed. Verify delivery before resending.', [
                        'card_id' => $current->id,
                        'exception_type' => $exception::class,
                    ]);
                }
            }
        }
    }

    /**
     * Route notifications for the mail channel.
     *
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return array|string
     */
    public function routeNotificationForMail($notification)
    {
        return [
            $this->model->email => $this->model->name,
        ];
    }
}
