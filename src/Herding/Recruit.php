<?php

declare(strict_types=1);

namespace App\Herding;

use App\World\Model\CharacterClass;

/**
 * A bot that could be signed up for a queue.
 */
final readonly class Recruit
{
    public function __construct(
        public int $guid,
        public string $name,
        public int $level,
        public ?CharacterClass $class,
    ) {
    }
}
