<?php

namespace App\Services\Ai;

/**
 * Cost arithmetic in US dollars, from the price grid (dollars per million tokens).
 *
 * @phpstan-type ModelPrice array{input: float, output: float, cache_read: float, cache_write: float}
 */
final class AiCost
{
    /**
     * Upper bound of one image (high-resolution tier: Claude 4.7 and later models).
     */
    public const int IMAGE_MAX_TOKENS = 4784;

    /**
     * Margin for what the API adds around our text (structured output instructions, roles).
     */
    public const int REQUEST_OVERHEAD_TOKENS = 1000;

    /**
     * Upper bound of the input tokens: one token per UTF-8 byte of text (a
     * deliberate overestimate) plus each image at ⌈width/28⌉ × ⌈height/28⌉,
     * capped at the model's maximum.
     *
     * @param  array<int, array{0: int, 1: int}>  $imageSizes  [width, height] in pixels
     */
    public static function estimateInputTokens(string $text, array $imageSizes = []): int
    {
        $tokens = strlen($text) + self::REQUEST_OVERHEAD_TOKENS;

        foreach ($imageSizes as [$width, $height]) {
            $tokens += min(
                (int) (ceil(max(1, $width) / 28) * ceil(max(1, $height) / 28)),
                self::IMAGE_MAX_TOKENS,
            );
        }

        return $tokens;
    }

    /**
     * Maximum cost of a call: every input token at the highest input rate and
     * the whole max_tokens at the output rate, for each possible attempt.
     *
     * @param  ModelPrice  $price
     */
    public static function maximumUsd(array $price, int $inputTokens, int $maxTokens, int $attempts = 1): float
    {
        $perAttempt = ($inputTokens * max($price['input'], $price['cache_write']) + $maxTokens * $price['output']) / 1_000_000;

        return round($perAttempt * max(1, $attempts), 6);
    }

    /**
     * Real cost of a call from the usage reported by the API.
     *
     * @param  ModelPrice  $price
     */
    public static function actualUsd(array $price, TokenUsage $usage): float
    {
        return round((
            $usage->inputTokens * $price['input']
            + $usage->outputTokens * $price['output']
            + $usage->cacheReadTokens * $price['cache_read']
            + $usage->cacheWriteTokens * $price['cache_write']
        ) / 1_000_000, 6);
    }
}
