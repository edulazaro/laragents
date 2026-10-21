<?php

namespace EduLazaro\Laragents\Tests\Fixtures;

use EduLazaro\Laragents\Tools\Tool;
use EduLazaro\Laragents\Tools\ToolContext;

/** Its result is the subject of the conversation, so it stays in the history. */
class DealTool extends Tool
{
    /**
     * @param array<int, string> $cards The hand it deals.
     */
    public function __construct(
        public array $cards = ['the tower', 'the star', 'the moon'],
    ) {}

    public function name(): string
    {
        return 'deal_cards';
    }

    public function description(): string
    {
        return 'Deals a hand of tarot cards. Takes no arguments.';
    }

    public function persistsInHistory(): bool
    {
        return true;
    }

    public function execute(array $args, ToolContext $context): array
    {
        return ['cards' => $this->cards];
    }
}
