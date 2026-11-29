<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\AgentLoop;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Testing\FakeChatClient;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use EduLazaro\Laragents\Tools\ToolContext;
use EduLazaro\Laragents\Tools\ToolRegistry;

/**
 * The output cap of a run: the one passed, then the config.
 *
 * One value in the config is one cap for every chat in the app, and a quick classifier and
 * a long report do not want the same one.
 */
class AgentLoopMaxTokensTest extends TestCase
{
    private function runLoop(FakeChatClient $chat, ?int $maxTokens = null): void
    {
        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

        (new AgentLoop($chat, new ToolRegistry()))->run(
            messages: [['role' => 'user', 'content' => 'hola']],
            model: 'claude-haiku-5-5',
            session: $session,
            context: ToolContext::make(),
            maxTokens: $maxTokens,
        );
    }

    public function test_a_cap_passed_to_the_run_wins_over_the_config(): void
    {
        config()->set('laragents.chat.max_response_tokens', 500);
        $chat = FakeChatClient::bind()->always('ok');

        $this->runLoop($chat, 1234);

        $this->assertSame(1234, $chat->lastCall()['maxTokens']);
    }

    public function test_without_one_it_reads_the_config(): void
    {
        config()->set('laragents.chat.max_response_tokens', 500);
        $chat = FakeChatClient::bind()->always('ok');

        $this->runLoop($chat);

        $this->assertSame(500, $chat->lastCall()['maxTokens']);
    }
}
