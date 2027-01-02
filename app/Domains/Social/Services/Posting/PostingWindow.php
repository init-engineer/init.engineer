<?php

namespace App\Domains\Social\Services\Posting;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One account, one attempt, one clock reading. All intervals are (now - window, now]. */
final class PostingWindow
{
    private const QUOTAS = [
        'post' => ['post_hour', 'post_day', 'new_post_hour', 'new_post_day'],
        'comment' => ['comment_window', 'comment_gap', 'new_comment_window', 'new_comment_gap'],
        'resend' => ['resend_hour'],
    ];

    private array $observed = [];
    private array $signals = [];
    private array $review = [];
    private int $wait = 0;
    private array $rules;
    private ?array $signature = null;
    private ?string $duplicate = null;
    private int $quotaSeconds = 0;
    private int $quotaLimit = 0;
    private int $signatureSeconds = 0;

    public function __construct(
        private readonly PostingAttempt $attempt,
        private readonly int $now,
        private readonly int $newUntil,
        string $key,
    ) {
        $this->rules = array_filter(config('posting_guard.rules'), static fn ($rule) =>
            in_array($rule['mode'], ['observe', 'enforce'], true)
        );

        if ($attempt->subjectId === null) {
            foreach (self::QUOTAS[$attempt->kind] as $name) {
                if ($this->applies($name)) {
                    $this->quotaSeconds = max($this->quotaSeconds, $this->rules[$name]['seconds']);
                    $this->quotaLimit = max($this->quotaLimit, $this->rules[$name]['limit']);
                }
            }
            if (isset($this->rules['duplicate_'.$attempt->kind])) {
                $this->duplicate = $attempt->fingerprint($key, normalize: true);
            }
        }

        if ($attempt->kind === 'resend' && config('risk_challenge.abnormal_resend') !== 'off') {
            $this->quotaSeconds = config('posting_guard.rules.resend_hour.seconds');
        }

        if ($attempt->kind !== 'resend') {
            $checkReply = $attempt->reply !== null && isset($this->rules['repeated_reply']);
            $this->signatureSeconds = max(
                $this->rules['repeated_destination']['seconds'] ?? 0,
                $this->rules['destination_burst']['seconds'] ?? 0,
                $checkReply ? $this->rules['repeated_reply']['seconds'] : 0,
            );
            if ($this->signatureSeconds || isset($this->rules['bulk_promotion'])) {
                $this->signature = PromotionSignature::make($attempt->text, $key, $checkReply);
                if ($this->signature && !$this->signature['invite'] && !isset($this->rules['repeated_destination'])) {
                    unset($this->signature['grams']);
                    if (!$this->signature['promotion']) {
                        $this->signature = null;
                    }
                    $this->signatureSeconds = $this->rules['destination_burst']['seconds'] ?? 0;
                }
            }
        }
    }

    public static function modes(PostingAttempt $attempt): array
    {
        $names = $attempt->subjectId === null ? self::QUOTAS[$attempt->kind] : [];
        if ($attempt->kind !== 'resend') {
            array_push($names, 'repeated_destination', 'destination_burst', 'bulk_promotion');
            if ($attempt->reply !== null) {
                $names[] = 'repeated_reply';
            }
            if ($attempt->subjectId === null) {
                $names[] = 'duplicate_'.$attempt->kind;
            }
        }

        $modes = array_column(array_intersect_key(config('posting_guard.rules'), array_flip($names)), 'mode');
        if ($attempt->kind === 'resend') {
            $modes[] = config('risk_challenge.abnormal_resend');
        }

        return $modes;
    }

    /** The Nth newest success determines retry time, even after a period of observation. */
    public function decide(Builder $history): PostingDecision
    {
        $kind = $this->attempt->kind;
        if ($this->quotaSeconds) {
            $successes = (clone $history)->where('kind', $kind)->orderByDesc('occurred_us')
                ->limit($this->quotaLimit)->pluck('occurred_us');
            foreach (self::QUOTAS[$kind] as $name) {
                if (!$this->applies($name)) {
                    continue;
                }
                $rule = $this->rules[$name];
                $edge = $successes->get($rule['limit'] - 1);
                if ($edge !== null) {
                    $until = $edge + $rule['seconds'] * 1_000_000;
                    $this->limit($name, str_starts_with($name, 'new_') ? min($this->newUntil, $until) : $until);
                }
            }
        }
        if ($this->duplicate) {
            $name = 'duplicate_'.$kind;
            $last = (clone $history)->where('kind', $name)->where('digest', $this->duplicate)->max('occurred_us');
            if ($last !== null) {
                $this->limit($name, $last + $this->rules[$name]['seconds'] * 1_000_000);
            }
        }
        if ($this->signature) {
            $this->checkDestinations($this->signatureSeconds
                ? (clone $history)->whereIn('kind', ['signal_post', 'signal_comment'])
                    ->get(['kind', 'occurred_us', 'card_id', 'subject_id', 'details'])
                : collect());
        }

        return new PostingDecision($this->observed, $this->signals, $this->review, $this->wait);
    }

    /** Separate lifetimes keep the daily quota independent of the short-lived digests. */
    public function events(int $id): array
    {
        $kind = $this->attempt->kind;
        $events = [];
        if ($this->quotaSeconds) {
            $events[] = [$kind, $this->quotaSeconds, []];
        }
        if ($this->duplicate) {
            $name = 'duplicate_'.$kind;
            $events[] = [$name, $this->rules[$name]['seconds'], ['digest' => $this->duplicate]];
        }
        if ($this->signature && $this->signatureSeconds) {
            $events[] = ['signal_'.$kind, $this->signatureSeconds, [
                'card_id' => $this->attempt->cardId ?? $id,
                'subject_id' => $id,
                'details' => json_encode($this->signature, JSON_THROW_ON_ERROR),
            ]];
        }

        return $events;
    }

    private function applies(string $name): bool
    {
        return isset($this->rules[$name]) && (!str_starts_with($name, 'new_') || $this->now < $this->newUntil);
    }

    private function limit(string $name, int $until): void
    {
        if ($until > $this->now && $this->enforced($name)) {
            $this->wait = max($this->wait, (int) ceil(($until - $this->now) / 1_000_000));
        }
    }

    private function enforced(string $name): bool
    {
        if ($this->rules[$name]['mode'] === 'observe') {
            $this->observed[] = $name;

            return false;
        }
        $this->signals[] = $name;

        return true;
    }

    private function checkDestinations(Collection $history): void
    {
        $current = $this->signature;
        $bulk = $this->rules['bulk_promotion'] ?? null;
        if ($bulk && $current['promotion'] && count($current['targets']) >= $bulk['limit'] && $this->enforced('bulk_promotion')) {
            $this->review[] = 'bulk_promotion';
        }

        // Count distinct cards separately for each destination. An A+B message
        // may not bridge an earlier card linking only to A and one linking only to B.
        $matches = [];
        $siblings = [];
        $reply = $this->rules['repeated_reply'] ?? null;
        foreach ($history as $row) {
            if ((int) $row->card_id === $this->attempt->cardId) {
                if ($current['invite'] && $row->kind === 'signal_comment'
                    && $row->occurred_us > $this->now - $reply['seconds'] * 1_000_000) {
                    $other = json_decode($row->details, true, flags: JSON_THROW_ON_ERROR);
                    if (($other['invite'] ?? false) && PromotionSignature::similar($current, $other)) {
                        $siblings[] = $row->subject_id;
                    }
                }
                continue;
            }
            $other = json_decode($row->details, true, flags: JSON_THROW_ON_ERROR);
            $shared = array_intersect($current['targets'], $other['targets']);
            if (!$shared) {
                continue;
            }
            foreach (['repeated_destination', 'destination_burst'] as $name) {
                $rule = $this->rules[$name] ?? null;
                if (!$rule || $row->occurred_us <= $this->now - $rule['seconds'] * 1_000_000) {
                    continue;
                }
                $match = $name === 'repeated_destination'
                    ? isset($other['grams']) && PromotionSignature::similar($current, $other)
                    : $current['promotion'] && $other['promotion'];
                if ($match) {
                    foreach ($shared as $target) {
                        $matches[$name][$target][$row->card_id] = true;
                    }
                }
            }
        }
        // Count existing threads without storing a second copy of parent identifiers.
        if ($siblings && count($siblings) >= $reply['limit'] - 1) {
            $threads = DB::table('social_comments')->whereIn('id', $siblings)
                ->where('card_id', $this->attempt->cardId)->where('platform_id', 1)
                ->whereNull('deleted_at')->where('reply', '!=', $this->attempt->reply)
                ->distinct()->count('reply');
            if (1 + $threads >= $reply['limit'] && $this->enforced('repeated_reply')) {
                $this->review[] = 'repeated_reply';
            }
        }
        foreach ($matches as $name => $destinations) {
            if (1 + max(array_map('count', $destinations)) >= $this->rules[$name]['limit'] && $this->enforced($name)) {
                $this->review[] = $name;
            }
        }
    }
}
