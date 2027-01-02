<?php

namespace App\Domains\Social\Services\Posting;

/**
 * Local text comparison only. Account-scoped digests cannot join different authors.
 */
final class PromotionSignature
{
    private const URL = '~(?<![a-z0-9@._-])
        (?:(?:https?://|www\.)[a-z0-9.-]+|(?:[a-z0-9-]+\.)+[a-z]{2,24})
        (?::[0-9]{1,5})?(?:[/?\#][^\s<>"\x27\x60，。！？、；：（）【】]*)?
    ~ixu';

    private const TECHNICAL_LINE = '~(?:
        \b(?:[a-z0-9_]*(?:exception|error)|traceback|stack\ trace|sqlstate|fatal|warning|warn|debug|info|logs?|curl|wget|console\.log)\b
        |錯誤|堆疊追蹤|連線失敗|無法連線
        |\b(?:connection\ (?:failed|refused)|not\ found|timed?\ out|bad\ gateway|access\ denied)\b
        |^\h*(?:\#\d+|\[?\d{4}-\d\d-\d\d|at\h+|(?:GET|POST|PUT|DELETE|HTTP/[0-9.]+)\h+)
        |=>|->|[;{}]\h*$|\w+\h*\(\h*["\x27]|(?:const|var|let)\h+\w+\h*=|=\h*["\x27]
    )~ixu';

    private const CONTACT = '~(?<![a-z0-9_.-])(?:
        (?<email>[a-z0-9_+.%\-]+@[a-z0-9.\-]+\.[a-z]{2,24})
        |(?<network>line|telegram|tg|wechat|discord|微信|賴)(?=\s|id|帳號|[:=：@])\s*(?:id|帳號)?\s*[:=：]?\s*@?(?<handle>[a-z0-9._\-]{4,64})
        |(?<phone>(?:\+886[\s-]?9|09)(?:[\s-]?\d){8})(?!\d)
    )~ixu';

    /** Normalize a transient copy only. Never change the submitted body or receipt. */
    private static function normalize(string $text): string
    {
        $text = preg_replace('/\p{Cf}+/u', '', mb_convert_kana(mb_substr($text, 0, 8192), 'as', 'UTF-8'));
        $text = preg_replace('~(?<![a-z])l[\h._-]*i[\h._-]*n[\h._-]*e(?=\h|id|[:=@])~i', 'LINE', $text);
        $text = preg_replace('~(?<![a-z])t[\h._-]+g(?=\h|id|[:=@])~i', 'TG', $text);
        $text = preg_replace('~\b(https?)\h*:\h*/\h*/\h*~i', '$1://', $text);

        return preg_replace('~(?<=[a-z0-9])\h*[.。]\h*(?=[a-z0-9])~i', '.', $text);
    }

    public static function redact(string $text): string
    {
        return preg_replace([self::CONTACT, self::URL], ['[聯絡帳號]', '[網址]'], self::normalize($text));
    }

    /** Only used in memory for moderation. Keep handles and URLs out of posting event rows. */
    public static function sources(string $text): array
    {
        $text = self::normalize($text);
        preg_match_all(self::URL, $text, $urls);
        $sources = [];
        foreach (array_slice($urls[0], 0, 32) as $url) {
            $url = rtrim($url, '.,!;:)]');
            $sources[] = ['kind' => 'url', 'value' => str_contains($url, '://') ? $url : 'https://'.$url];
        }
        preg_match_all(self::CONTACT, $text, $accounts, PREG_SET_ORDER);
        foreach (array_slice($accounts, 0, 32) as $match) {
            if (!empty($match['handle'])) {
                $network = match ($match['network']) {
                    '微信' => 'wechat', '賴' => 'line', default => $match['network'],
                };
                $sources[] = ['kind' => 'contact', 'value' => $network.':'.rtrim($match['handle'], '.')];
            }
        }

        return $sources;
    }

    private static function extract(string $text): array
    {
        $text = self::normalize($text);
        $text = preg_replace('~\x60{3}.*?(?:\x60{3}|$)|\x60[^\x60\n]*\x60|<pre\b[^>]*>.*?</pre>|<code\b[^>]*>.*?</code>~isu', ' ', $text);
        // Exclude quoted evidence rather than whitelisting a post for mentioning fraud.
        $text = preg_replace('~^\h*>.*$~mu', ' ', $text);
        if (preg_match('/檢舉|示警|詐騙|過濾|封鎖|檢測|廣告範例|風險提醒/u', $text)) {
            $text = preg_replace('/「[^」]*」|『[^』]*』|“[^”]*”|"[^"]*"/u', ' ', $text);
        }
        $text = preg_replace('/^(?=[^\n]*(?:檢舉|示警|詐騙|風險提醒))(?=[^\n]*(?:請勿|小心|不要上當|切勿|不要相信|別上當))[^\n]*$/mu', ' ', $text);
        $text = implode("\n", array_filter(preg_split('/\R/u', $text), static fn ($line) =>
            !preg_match(self::TECHNICAL_LINE, preg_replace(self::URL, ' ', $line))
        ));
        $text = preg_replace('/加\h*(?=(?:line|tg|telegram|微信|賴)(?:\h|id|[:=@]))/iu', '加我 ', $text);

        $destinations = [];
        $text = preg_replace_callback(self::URL, static function ($match) use (&$destinations) {
            $url = self::canonicalUrl($match[0]);
            if ($url !== null) {
                $destinations['url:'.$url] = true;
            }

            return ' ';
        }, $text);
        $text = preg_replace_callback(self::CONTACT, static function ($match) use (&$destinations) {
            if (!empty($match['email'])) {
                $target = 'mail:'.strtolower($match['email']);
            } elseif (!empty($match['phone'])) {
                $target = 'tel:'.preg_replace('/^\+886/', '0', preg_replace('/[\s-]/', '', $match['phone']));
            } else {
                $network = match (strtolower($match['network'])) {
                    'tg', 'telegram' => 'telegram',
                    'wechat', '微信' => 'wechat',
                    'discord' => 'discord',
                    default => 'line',
                };
                $target = $network.':'.strtolower(rtrim($match['handle'], '.'));
            }
            $destinations[$target] = true;

            return ' ';
        }, $text);

        $copy = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
        return [$copy, array_keys($destinations)];
    }

    /**
     * Require an actual offer and a way to act on it. URL paths, handles, code
     * and quoted evidence are not words in the pitch. No speaker attributes.
     */
    public static function solicitation(string $text): ?string
    {
        [$copy, $targets] = self::extract($text);
        $gain = preg_match('/保證(?:獲利|收益|回本|賺錢)|穩賺不賠|日賺[0-9一二三四五六七八九十百千萬]|免審核貸款|貸款免審核|娛樂城|首儲|高額返利|guaranteedprofits/iu', $copy);
        $sale = preg_match('/限時(?:特價|折扣|優惠)|代購|團購|促銷|特價|折扣碼|買一送一|discount|onsale/iu', $copy);
        $act = preg_match('/私訊|聯絡|加我|加賴|加入(?!購物車|討論)|洽詢|立即(?:註冊|申辦|購買|下單|領取|點擊)|留言(?:1|加一)|點此|buynow|joinnow|signup/iu', $copy);
        if (!$gain && !$sale) {
            return null;
        }
        if (!$act) {
            return $targets ? 'weak_offer' : null;
        }
        foreach ($targets as $target) {
            if (!str_starts_with($target, 'url:')) {
                return 'solicit_chat';
            }
        }
        if ($targets) {
            return 'solicit_url';
        }

        return $gain && preg_match('/私訊(?:我|領取|加入|報名|了解詳情)|留言(?:1|加一)|加我|帶你賺/u', $copy)
            ? 'solicit_text' : 'weak_offer';
    }

    public static function make(string $text, string $key, bool $checkReply = false): ?array
    {
        [$copy, $destinations] = self::extract($text);
        $promotion = (bool) preg_match('/優惠|限時|免費|領取|加入|私訊|聯絡|加賴|報名|抽獎|點擊|賺錢|下單|折扣|立即|團購|促銷|加我|buynow|signup|discount|joinnow/iu', $copy);
        $invite = $checkReply && preg_match('/私訊|加我|加賴|聯絡|點此|留言1/u', $copy)
            && preg_match('/領取|體驗|試用|優惠|下單|活動名額|折扣|賺錢/u', $copy);
        if ((!$destinations && !$invite) || mb_strlen($copy) < ($promotion ? 4 : 8)) {
            return null;
        }

        // Use a bounded set of keyed character bigrams. Neither the text nor the
        // sequence of the bigrams is needed to compute the Sørensen–Dice score.
        $chars = mb_str_split(mb_substr($copy, 0, 512));
        $grams = [];
        for ($i = 1; $i < count($chars); $i++) {
            $grams[] = substr(hash_hmac('sha256', 'gram:'.$chars[$i - 1].$chars[$i], $key), 0, 16);
        }
        sort($grams, SORT_STRING);

        return [
            'targets' => array_map(
                static fn ($target) => hash_hmac('sha256', $target, $key),
                array_slice($destinations, 0, 32)
            ),
            'grams' => array_slice(array_unique($grams), 0, 96),
            'promotion' => $promotion,
            'invite' => $invite,
        ];
    }

    public static function similar(array $left, array $right): bool
    {
        $matches = count(array_intersect($left['grams'], $right['grams']));

        return 2 * $matches >= config('posting_guard.similarity') * (count($left['grams']) + count($right['grams']));
    }

    private static function canonicalUrl(string $url): ?string
    {
        $url = rtrim($url, '.,!;:)]');
        $parts = parse_url(str_contains($url, '://') ? $url : 'https://'.$url);
        if (empty($parts['host']) || !str_contains($parts['host'], '.')) {
            return null;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        $port = $parts['port'] ?? null;
        if ($port && $port !== (strtolower($parts['scheme']) === 'https' ? 443 : 80)) {
            $host .= ':'.$port;
        }
        $params = array_filter(explode('&', $parts['query'] ?? ''), static function ($pair) {
            return $pair !== '' && !preg_match('/^(?:utm_[^=]+|fbclid|gclid)=/i', $pair);
        });
        sort($params, SORT_STRING);

        return $host.rtrim($parts['path'] ?? '', '/')
            .($params ? '?'.implode('&', $params) : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
