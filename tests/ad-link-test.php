<?php

define('ABSPATH', __DIR__);

function wp_strip_all_tags($text) { return strip_tags((string) $text); }
function wp_parse_url($url) { return parse_url($url); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function __($text, $domain = '') { return $text; }

require dirname(__DIR__) . '/includes/rules/class-word-filter.php';
require dirname(__DIR__) . '/includes/rules/class-blacklist.php';
require dirname(__DIR__) . '/includes/rules/class-local-precheck.php';
require dirname(__DIR__) . '/includes/rules/class-trust.php';
require dirname(__DIR__) . '/includes/ai/class-prompt-builder.php';
require dirname(__DIR__) . '/includes/class-logger.php';
require dirname(__DIR__) . '/includes/class-engine.php';

use AICommentAudit\AI\PromptBuilder;
use AICommentAudit\Engine;
use AICommentAudit\Rules\LocalPrecheck;
use AICommentAudit\Rules\WordFilter;

$checks = 0;
$check = static function ($condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};

$comment = '那会儿看产房视角挺重要，<a href="https://stadium-view.example/" target="_blank" rel="noopener">stadium view</a> 上找找感觉。';
$check(WordFilter::normalize($comment) === '那会儿看产房视角挺重要，stadium view 上找找感觉。', 'AI text keeps readable anchor text');
$check(LocalPrecheck::linkCount($comment) === 1, 'HTML href survives link counting');
$check(LocalPrecheck::hasLinkMarkup($comment), 'HTML link markup is detected');
$check(LocalPrecheck::linkCount('[stadium view](https://stadium-view.example/)') === 1, 'Markdown destination survives link counting');
$check(LocalPrecheck::hasLinkMarkup('[stadium view](https://stadium-view.example/)'), 'Markdown link is detected');
$check(!LocalPrecheck::hasLinkMarkup('产房视角挺重要，stadium view 上找找感觉。'), 'Plain brand mention is not treated as link evidence');

$messages = PromptBuilder::build(['text' => WordFilter::normalize($comment)], [], ['has_link_markup' => true]);
$check(strpos($messages[0]['content'], 'features.has_link_markup=true') !== false, 'Prompt explains preserved link signal');
$check(strpos($messages[1]['content'], '"has_link_markup":true') !== false, 'AI payload carries preserved link signal');

$merge = new ReflectionMethod(Engine::class, 'merge');
$merge->setAccessible(true);
$decide = static function (array $ai, string $trust = 'new', string $text = '') use ($merge): array {
    return $merge->invoke(null, $ai, $trust, ['text' => $text], [], [], false);
};
$adReview = ['decision' => 'review', 'category' => 'ad', 'confidence' => 0.72, 'on_topic' => false];
$result = $decide($adReview, 'new', $comment);
$check($result['decision'] === 'rejected' && $result['reason_code'] === 'ai_linked_offtopic_ad', 'High-confidence off-topic linked ad is rejected');

$lowConfidence = $adReview;
$lowConfidence['confidence'] = 0.69;
$check($decide($lowConfidence, 'new', $comment)['decision'] === 'waiting', 'Low-confidence linked ad stays in review');

$onTopic = $adReview;
$onTopic['on_topic'] = true;
$check($decide($onTopic, 'new', $comment)['decision'] === 'waiting', 'On-topic linked ad is not automatically rejected');
$check($decide($adReview, 'new', '产房视角挺重要，stadium view 上找找感觉。')['decision'] === 'waiting', 'Unlinked brand mention is not automatically rejected');

$trustedLow = $adReview;
$trustedLow['confidence'] = 0.89;
$check($decide($trustedLow, 'trusted', $comment)['decision'] === 'waiting', 'Trusted threshold is respected');
$trustedHigh = $adReview;
$trustedHigh['confidence'] = 0.90;
$check($decide($trustedHigh, 'trusted', $comment)['decision'] === 'rejected', 'Trusted threshold rejects at its configured boundary');

echo "Linked ad moderation: {$checks} checks passed\n";
