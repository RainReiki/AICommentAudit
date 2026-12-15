<?php

namespace AICommentAudit\Rules;

defined('ABSPATH') || exit;

/**
 * Local soft signals.
 */
final class LocalPrecheck
{
    /**
     * @param string $text
     * @return int
     */
    public static function linkCount($text): int
    {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $urls = Blacklist::extractUrls($text);

        // 标签清理前读取 href，避免锚文本变成普通文字后丢失链接证据。
        if (preg_match_all("~\\bhref\\s*=\\s*[\"']([^\"']+)[\"']~iu", $text, $matches)) {
            foreach ($matches[1] as $url) {
                $url = trim((string) $url);
                if ($url !== '') {
                    $urls[] = $url;
                }
            }
        }

        $unique = [];
        foreach ($urls as $url) {
            $value = trim((string) $url);
            $parts = wp_parse_url(strpos($value, '://') === false && strpos($value, '//') !== 0
                ? 'http://' . $value
                : $value);
            $key = is_array($parts) && !empty($parts['host'])
                ? strtolower((string) $parts['host']) . rtrim((string) ($parts['path'] ?? ''), '/')
                    . (string) ($parts['query'] ?? '')
                : strtolower($value);
            $unique[$key] = true;
        }

        return count($unique);
    }

    /**
     * 判断正文是否包含 HTML/Markdown 锚点或可见网址。
     *
     * @param string $text
     * @return bool
     */
    public static function hasLinkMarkup($text): bool
    {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_match("~<a\\b[^>]*\\bhref\\s*=\\s*[\"'][^\"']+[\"'][^>]*>~iu", $text) === 1
            || preg_match('~\[[^\]]+\]\(\s*(?:https?://|//|www\.)[^)]*\)~iu', $text) === 1
            || !empty(Blacklist::extractUrls($text));
    }

    /**
     * @param array $comment
     * @param array $settings
     * @param string $trustLevel
     * @return string[]
     */
    public static function flags(array $comment, array $settings, $trustLevel): array
    {
        $flags = [];
        $rawText = (string) ($comment['text'] ?? '');
        $linkCount = self::linkCount($rawText);
        $linkLimit = max(0, (int) ($settings['linkLimit'] ?? 3));

        if ($linkLimit >= 0 && $linkCount > $linkLimit) {
            $flags[] = 'too_many_links';
        }

        if (self::hasLinkMarkup($rawText)) {
            $flags[] = 'has_link_markup';
        }

        if ($trustLevel === 'new' && $linkCount > 0) {
            $flags[] = 'new_user_with_link';
        }

        if (WordFilter::matchSuspect($comment, $settings) !== null) {
            $flags[] = 'suspect_word';
        }

        return $flags;
    }
}
