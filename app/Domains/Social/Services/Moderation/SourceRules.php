<?php

namespace App\Domains\Social\Services\Moderation;

use App\Domains\Social\Services\Posting\PromotionSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SourceRules
{
    public const KINDS = ['domain' => '網域', 'url' => '目的網址', 'contact' => '聯絡帳號'];
    public const CLASSES = ['unknown' => '未知', 'trusted' => '可信', 'malicious' => '已確認惡意'];
    private const URL = '~https?://[^\s<>"\'，。！？、（）]+~iu';
    private const DOMAIN = '~(?<![a-z0-9_.@/-])(?:[a-z0-9-]+\.)+[a-z]{2,63}(?![a-z0-9_.-])~i';
    private const CONTACT = '~(?<![a-z0-9_])(line|telegram|tg|wechat|discord)\s*(?:id)?\s*[:：]\s*(@?[a-z0-9_.-]{2,64})(?![a-z0-9_.-])~iu';

    public function digest(string $kind, string $value): ?string
    {
        $value = trim($value);
        if ($kind === 'contact') {
            if (!preg_match(self::CONTACT, $value, $match) || $match[0] !== $value) {
                return null;
            }
            $network = strtolower($match[1]);
            $value = ($network === 'tg' ? 'telegram' : $network) . ':' . strtolower(ltrim($match[2], '@'));
        } elseif ($kind === 'url' || $kind === 'domain') {
            $parts = $kind === 'url' ? parse_url($value) : ['host' => $value];
            $host = strtolower(rtrim($parts['host'] ?? '', '.'));
            // Only DNS host names. Reject IP literals and numeric browser host aliases.
            if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !preg_match('/\.[a-z][a-z0-9-]*$/D', $host)
                || preg_match('/\.0x[0-9a-f]+$/D', $host) || filter_var($host, FILTER_VALIDATE_IP)) {
                return null;
            }
            if ($kind === 'url') {
                $scheme = strtolower($parts['scheme'] ?? '');
                $path = $parts['path'] ?? '/';
                if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
                    || preg_match('/[\s\\\\]/u', $value) || ($path === '/' && empty($parts['query']))) {
                    return null;
                }
                $port = $parts['port'] ?? null;
                $suffix = !$port || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port;
                $value = $scheme . '://' . $host . $suffix . $path
                    . (isset($parts['query']) ? '?' . $parts['query'] : '')
                    . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
            } else {
                $value = $host;
            }
        } else {
            return null;
        }

        return hash_hmac('sha256', 'source:' . $kind . ':' . $value, config('app.key'));
    }

    /** Input may also include transient, extracted ['kind' => 'url', 'value' => '...'] pairs. */
    public function identify(string $text, array $sources = []): array
    {
        preg_match_all(self::URL, $text, $urls);
        foreach ($urls[0] as $url) {
            $sources[] = ['kind' => 'url', 'value' => rtrim($url, '.,!?;:')];
        }
        preg_match_all(self::DOMAIN, preg_replace(self::URL, '', $text), $domains);
        foreach ($domains[0] as $domain) {
            $sources[] = ['kind' => 'domain', 'value' => $domain];
        }
        preg_match_all(self::CONTACT, $text, $accounts);
        foreach ($accounts[0] as $account) {
            $sources[] = ['kind' => 'contact', 'value' => $account];
        }

        $result = [];
        foreach ($sources as $source) {
            $kind = $source['kind'] ?? '';
            $value = $source['value'] ?? '';
            if (!is_string($kind) || !is_string($value) || strlen($value) > 2048) {
                continue;
            }
            if ($kind === 'url' && ($host = parse_url($value, PHP_URL_HOST))) {
                if ($hash = $this->digest('domain', $host)) {
                    $result[$hash] = 'domain';
                }
            }
            if ($hash = $this->digest($kind, $value)) {
                $result[$hash] = $kind;
            }
        }

        return $result;
    }

    /** Shared by local writes and changed imported text. No account inference for imports. */
    public function inspect(string $text, array $repeat = []): array
    {
        $reasons = [];
        foreach ($repeat as $rule) {
            $reasons[] = $rule === 'repeated_reply' ? 'repeat_reply' : 'repeat_link';
        }
        $mode = config('social_moderation.solicitation');
        if (in_array($mode, ['observe', 'enforce'], true) && ($reason = PromotionSignature::solicitation($text))) {
            $disposition = $reason === 'weak_offer' ? 'observe' : $mode;
            $this->countHit($reason, $disposition);
            if ($disposition === 'enforce') {
                $reasons[] = $reason;
            }
        }
        $assessment = $this->assess($text, PromotionSignature::sources($text), (bool) $reasons);
        $assessment['reasons'] = array_values(array_unique(array_merge($assessment['reasons'], $reasons)));
        $assessment['hold'] = (bool) $assessment['reasons'];

        return $assessment;
    }

    private function countHit(string $kind, string $mode): void
    {
        $counter = ['day' => today()->toDateString(), 'kind' => $kind, 'mode' => $mode];
        rescue(static function () use ($counter) {
            DB::table('social_moderation_counts')->insertOrIgnore($counter);
            DB::table('social_moderation_counts')->where($counter)->increment('hits');
        }, report: false);
    }

    /** A domain alone (even a listed platform) never establishes abuse. */
    public function assess(string $text, array $sources = [], bool $corroborated = false): array
    {
        $modes = config('social_moderation.sources');
        $keys = array_filter($this->identify($text, $sources), fn ($kind) => ($modes[$kind] ?? 'off') !== 'off');
        $signals = [];
        if ($keys) {
            $read = fn () => DB::table('social_moderation_sources')->whereIn('digest', array_keys($keys))
                ->where('classification', 'malicious')->get();
            $hits = in_array('enforce', array_intersect_key($modes, array_flip($keys)), true)
                ? $read() : rescue($read, collect(), report: false);
            foreach ($hits->groupBy('kind') as $kind => $matches) {
                $mode = $modes[$kind] === 'enforce' ? 'enforce' : 'observe';
                $this->countHit($kind, $mode);
                if ($mode === 'enforce' && ($kind !== 'domain' || $corroborated)) {
                    $signals[] = 'source_' . $kind;
                }
            }
        }

        return ['hold' => (bool) $signals, 'reasons' => $signals, 'sources' => $signals ? $keys : []];
    }

    public function classify(string $kind, string $digest, string $classification, string $reason, int $actor): void
    {
        if (!isset(self::KINDS[$kind], self::CLASSES[$classification]) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw ValidationException::withMessages(['value' => '請確認來源的格式。']);
        }

        DB::transaction(function () use ($kind, $digest, $classification, $reason, $actor) {
            $table = DB::table('social_moderation_sources');
            $table->insertOrIgnore(compact('kind', 'digest', 'classification') + ['created_at' => now(), 'updated_at' => now()]);
            $source = $table->where(compact('digest', 'kind'))->lockForUpdate()->firstOrFail();
            $table->update(['classification' => $classification, 'updated_at' => now()]);
            DB::table('social_moderation_source_changes')->insert([
                'source_id' => $source->id, 'actor_id' => $actor, 'classification' => $classification,
                'reason' => $reason, 'created_at' => now(),
            ]);
        });
    }

    public static function excerpt(string $text): string
    {
        $text = PromotionSignature::redact($text);
        $text = preg_replace([self::URL, self::CONTACT], ['[網址]', '[聯絡帳號]'], $text);
        $text = preg_replace('~[\w.+-]*@[^\s，。]+|(?:[a-f0-9]*:){2,}[a-f0-9:]*|(?:\d[\d(). +\-]{5,}\d)~iu', '[已遮蔽]', $text);
        $text = preg_replace(self::DOMAIN, '[網域]', $text);

        return mb_strimwidth($text, 0, 320, '…');
    }
}
