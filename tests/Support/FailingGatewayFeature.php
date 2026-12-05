<?php

namespace Tests\Support;

use LogicException;

/**
 * A gateway function that fails after Claude has answered (unexpected error).
 */
class FailingGatewayFeature extends FakeGatewayFeature
{
    public function present(array $answer, array $input): array
    {
        throw new LogicException('Panne inattendue.');
    }
}
