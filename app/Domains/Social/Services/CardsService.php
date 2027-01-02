<?php

namespace App\Domains\Social\Services;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\Image\ImagesGenerator;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Exceptions\GeneralException;
use App\Services\BaseService;
use Carbon\Carbon;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Class CardsService.
 *
 * @extends BaseService
 */
class CardsService extends BaseService
{
    /**
     * CardsService constructor.
     *
     * @param Cards $cards
     */
    public function __construct(Cards $cards)
    {
        $this->model = $cards;
    }

    /**
     * @param array $data
     *
     * @return mixed
     * @throws GeneralException
     */
    public function registerCards(array $data = []): Cards
    {
        DB::beginTransaction();

        try {
            $cards = $this->createCards($data);
        } catch (Exception $e) {
            DB::rollBack();

            throw new GeneralException(__('There was a problem creating your cards.'));
        }

        DB::commit();

        return $cards;
    }

    /**
     * @param int    $paged
     * @param string $orderBy
     * @param string $sort
     *
     * @return mixed
     */
    public function getPaginated($paged = 25, $orderBy = 'updated_at', $sort = 'desc') : LengthAwarePaginator
    {
        return $this->model
            ->active(false)
            ->blockade(false)
            ->orderBy($orderBy, $sort)
            ->paginate($paged);
    }


    /**
     * @param int    $paged
     * @param string $orderBy
     * @param string $sort
     *
     * @return mixed
     */
    public function getActivePaginated($paged = 25, $orderBy = 'updated_at', $sort = 'desc') : LengthAwarePaginator
    {
        return $this->model
            ->active()
            ->publish()
            ->orderBy($orderBy, $sort)
            ->paginate($paged);
    }

    /**
     * @param array $data
     *
     * @return Cards
     * @throws GeneralException
     * @throws \Throwable
     */
    public function store(array $data = []): Cards
    {
        DB::beginTransaction();

        try {
            $cards = $this->createCards([
                'model_id' => $data['model_id'],
                'content' => $data['content'],
                'config' => $data['config'],
                'picture' => $data['picture'],
                'ip_address' => $data['ip_address'],
                'user_agent' => $data['user_agent'],
            ]);
        } catch (Exception $e) {
            DB::rollBack();

            throw new GeneralException(__('There was a problem creating this cards. Please try again.'));
        }

        // event(new CardsCreated($cards));

        DB::commit();

        return $cards;
    }

    /**
     * @param Cards $cards
     * @param array $data
     *
     * @return Cards
     * @throws \Throwable
     */
    public function update(Cards $cards, array $data = []): Cards
    {
        // Contribution already holds the author and card locks through moderation and receipt creation.
        if ($cards->content === $data['content']) {
            return $cards;
        }
        $revision = $this->revision($cards, $data['content']);
        if ($revision !== null) {
            DB::afterRollBack(fn () => Storage::disk('local')->delete($revision));
            $cards->config = array_replace($cards->config, ['display_image' => $revision]);
        }
        $cards->content = $data['content'];
        if (!$cards->save()) {
            throw new GeneralException(__('There was a problem updating this cards. Please try again.'));
        }

        return $cards;
    }

    private function revision(Cards $card, string $content): ?string
    {
        $config = $card->config;
        $local = $card->picture['local'] ?? '';
        $type = $config['type'] ?? null;
        $otherSource = !empty($card->picture['storage']) || !empty($card->picture['imgur']);
        // Placeholder and text-only rows have no article image to refresh.
        if (!$otherSource && !isset($config['display_image'])
            && ($local === 'img/default/800x600.png' || ($local === '' && $type !== 'article'))) {
            return null;
        }
        if (is_string($local) && $type === 'picture' && !preg_match('~^(private|storage)/cards/images/~', $local)) {
            return null;
        }
        if ($type !== 'article' || !is_string($local) || $otherSource
            || !preg_match('~^(private|storage)/cards/images/[\w-]+\.jpe?g$~D', $local)
            || !in_array($config['theme'] ?? null, ImagesGenerator::THEMES, true)
            || !in_array($config['font'] ?? null, array_keys(ImagesGenerator::FONTS), true)
            || !is_bool($config['ads']['result'] ?? null)) {
            throw ValidationException::withMessages([
                'content' => '無法確認原圖來源或樣式。請先核對並還原原稿的圖片、主題、字型及廣告設定，再儲存修改。',
            ]);
        }

        try {
            $image = app(ImagesGenerator::class)->content($content)
                ->theme($config['theme'])->font($config['font'])->build($config['ads']);
            if (($image['result'] ?? false) && isset($image['picture']) && Storage::disk('local')->exists($image['picture'])) {
                return $image['picture'];
            }
        } catch (ValidationException $error) {
            throw ValidationException::withMessages(['content' => isset($error->errors()['config.font'])
                ? '原字型無法使用，請先恢復字型後再編輯。' : $error->getMessage()]);
        } catch (\Throwable) {
            // Storage and renderer exceptions can contain local paths.
        }

        throw ValidationException::withMessages(['content' => '圖卡更新失敗，請確認原稿素材及儲存空間後再試。']);
    }

    /**
     * @param Cards $cards
     * @param User $user
     * @param string
     *
     * @return Cards
     * @throws GeneralException
     */
    public function blockade(Cards $cards, User $user, string $remarks): Cards
    {
        DB::beginTransaction();

        try {
            $cards->update([
                'blockade' => true,
                'blockade_by' => $user->id,
                'blockade_remarks' => $remarks ?? null,
                'blockade_at' => Carbon::now(),
            ]);
        } catch (Exception $e) {
            DB::rollBack();

            throw new GeneralException(__('There was a problem blocking this cards. Please try again.'));
        }

        // event(new CardsBlockaded($cards, $user, $remarks));

        DB::commit();

        return $cards;
    }

    /**
     * @param Cards $cards
     * @param $status
     *
     * @return Cards
     * @throws GeneralException
     */
    public function mark(Cards $cards, $status): Cards
    {
        return DB::transaction(function () use ($cards, $status) {
            $current = $this->lockForReview($cards);
            abort_unless($current, 404);
            if ($status) {
                $this->ensurePublishable($current);
            }
            $current->active = $status;
            if (!$current->save()) {
                throw new GeneralException(__('There was a problem updating this cards. Please try again.'));
            }

            return $current;
        }, 3);
    }

    /** Serialize approval, voting and moderation on the same card. */
    public function lockForReview(Cards $card): ?Cards
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::table('social_cards')->where('id', $card->id)->update(['id' => DB::raw('id')]);
        }
        User::withoutEagerLoads()->lockForUpdate()->find($card->model_id, ['id']);

        return Cards::where('model_type', $card->model_type)->where('model_id', $card->model_id)
            ->lockForUpdate()->find($card->id);
    }

    /** Called under the review lock. Only the transition to active sends anything. */
    public function approve(Cards $card, bool $dispatch = true): void
    {
        $this->ensurePublishable($card);
        if ($card->isActive()) {
            return;
        }

        $card->active = true;
        if (!$card->save()) {
            throw new GeneralException(__('There was a problem updating this cards. Please try again.'));
        }
        DB::afterCommit(function () use ($card, $dispatch) {
            $card->sendPublishNotification();
            if ($dispatch) {
                app(CardDelivery::class)->schedule($card->id, Platform::ACTION_PUBLISH);
            }
        });
    }

    public function ensurePublishable(Cards $cards): void
    {
        abort_unless($cards->isPublish() && app(ModerationGate::class)->allows($cards), 404);
        abort_unless($cards->canBePublished(), 403,
            __('The author needs an active account and a verified email address before publication.'));
    }

    /**
     * @param Cards $cards
     *
     * @return Cards
     * @throws GeneralException
     */
    public function delete(Cards $cards): Cards
    {
        if ($this->deleteById($cards->id)) {
            // event(new CardsDeleted($cards));

            return $cards;
        }

        throw new GeneralException('There was a problem deleting this cards. Please try again.');
    }

    /**
     * @param Cards $cards
     *
     * @throws GeneralException
     * @return Cards
     */
    public function restore(Cards $cards): Cards
    {
        return DB::transaction(function () use ($cards) {
            $current = Cards::onlyTrashed()->lockForUpdate()->findOrFail($cards->id);
            abort_unless($current->model_type === User::class, 403);
            app(Posting\Contribution::class)->contributor($current->model_id);
            if (!$current->restore()) {
                throw new GeneralException(__('There was a problem restoring this cards. Please try again.'));
            }

            return $current;
        });
    }

    /**
     * @param Cards $cards
     *
     * @return bool
     * @throws GeneralException
     */
    public function destroy(Cards $cards): bool
    {
        if ($cards->forceDelete()) {
            // event(new CardsDestroyed($cards));

            return true;
        }

        throw new GeneralException(__('There was a problem permanently deleting this cards. Please try again.'));
    }

    /**
     * @param array $data
     *
     * @return Cards
     */
    protected function createCards(array $data = []): Cards
    {
        return $this->model::create([
            'model_type' => User::class,
            'model_id' => $data['model_id'],
            'content' => $data['content'],
            'config' => $this->createConfig($data['config']),
            'picture' => $this->createImage($data['picture']),
            'active' => $data['active'] ?? false,
            'blockade' => $data['blockade'] ?? false,
            'ip_address' => $data['ip_address'] ?? null,
            'user_agent' => $data['user_agent'] ?? null,
        ]);
    }

    /**
     * @param array $data
     *
     * @return array
     */
    protected function createConfig(array $data = []): array
    {
        return [
            'type' => $data['type'],
            'theme' => $data['theme'] ?? null,
            'font' => $data['font'] ?? null,
            'ads' => $data['ads'] ?? null,
        ];
    }

    /**
     * @param array $data
     *
     * @return array
     */
    protected function createImage(array $data = []): array
    {
        return [
            'local' => $data['local'] ?? null,
            'storage' => $data['storage'] ?? null,
            'imgur' => $data['imgur'] ?? null,
        ];
    }
}
