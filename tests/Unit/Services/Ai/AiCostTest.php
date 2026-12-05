<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\AiCost;
use App\Services\Ai\TokenUsage;
use PHPUnit\Framework\TestCase;

class AiCostTest extends TestCase
{
    private const array OPUS = ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00];

    public function test_text_estimate_counts_one_token_per_byte_plus_the_overhead(): void
    {
        // 9 characters, 11 bytes: each "é" counts twice.
        $this->assertSame(AiCost::REQUEST_OVERHEAD_TOKENS + 11, AiCost::estimateInputTokens('Référence'));
    }

    public function test_image_estimate_uses_28_pixel_patches_and_is_capped(): void
    {
        $base = AiCost::estimateInputTokens('');

        $this->assertSame($base + 64, AiCost::estimateInputTokens('', [[200, 200]]));
        $this->assertSame($base + 1296, AiCost::estimateInputTokens('', [[1000, 1000]]));
        $this->assertSame($base + AiCost::IMAGE_MAX_TOKENS, AiCost::estimateInputTokens('', [[3840, 2160]]));
        $this->assertSame($base + 64 + 1296, AiCost::estimateInputTokens('', [[200, 200], [1000, 1000]]));
    }

    public function test_maximum_cost_prices_input_at_the_highest_rate_and_every_attempt(): void
    {
        // 10 000 input tokens at $5 (cache write) + 2 000 output tokens at $20 = $0.09 per attempt.
        $this->assertSame(0.09, AiCost::maximumUsd(self::OPUS, 10_000, 2_000));
        $this->assertSame(0.18, AiCost::maximumUsd(self::OPUS, 10_000, 2_000, attempts: 2));
    }

    public function test_actual_cost_prices_each_kind_of_token(): void
    {
        $usage = new TokenUsage(inputTokens: 1_000, outputTokens: 500, cacheReadTokens: 2_000, cacheWriteTokens: 400);

        // 1000×4 + 500×20 + 2000×0.2 + 400×5 = 16 400 → $0.0164
        $this->assertSame(0.0164, AiCost::actualUsd(self::OPUS, $usage));
    }
}
