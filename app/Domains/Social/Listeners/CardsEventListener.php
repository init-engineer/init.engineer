<?php

namespace App\Domains\Social\Listeners;

use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Models\Platform;

/**
 * Class CardsEventListener.
 */
class CardsEventListener
{
    /**
     * @param $event
     */
    public function onArticleCreated($event)
    {
        $this->notification(array(
            'id' => $event->cards->id,
        ));
    }

    /**
     * @param $event
     */
    public function onPictureCreated($event)
    {
        $this->notification(array(
            'id' => $event->cards->id,
        ));
    }

    /**
     * Register the listeners for the subscriber.
     *
     * @param \Illuminate\Events\Dispatcher $events
     */
    public function subscribe($events)
    {
        $events->listen(
            ArticleCreated::class,
            'App\Domains\Social\Listeners\CardsEventListener@onArticleCreated'
        );

        $events->listen(
            PictureCreated::class,
            'App\Domains\Social\Listeners\CardsEventListener@onPictureCreated'
        );
    }

    /**
     * @param array $data
     *
     * @return void
     */
    private function notification(array $data): void
    {
        app(CardDelivery::class)->schedule($data['id'], Platform::ACTION_NOTIFICATION);
    }
}
