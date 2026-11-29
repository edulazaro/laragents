<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\AgentLoop;
use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Clients\OpenAiClient;
use EduLazaro\Laragents\Contracts\UsageRecorder;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\EchoTool;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use EduLazaro\Laragents\Tools\ToolContext;
use EduLazaro\Laragents\Tools\ToolRegistry;
use Illuminate\Support\Facades\Http;

/**
 * What the model was thinking when it called a tool, in the next call of the same run.
 *
 * The turn used to go back rebuilt as text and tool calls, so in every round of the loop
 * the model saw what it had asked for and not why. Within one run the history only grows
 * at the end, so the thinking blocks can go back unchanged and in their place; across
 * runs the history is rebuilt and summarised, so they are never stored.
 */
class ThinkingInTheLoopTest extends TestCase
{
    private const TURN = [
        ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'echo_tool', 'input' => ['value' => 'hola']],
    ];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.openai.api_key', 'test-key');
        $app['config']->set('laragents.anthropic.api_key', 'test-key');
    }

    private function runLoop(): void
    {
        $registry = new ToolRegistry();
        $registry->register($tool = new EchoTool());

        (new AgentLoop(new AnthropicClient($this->app->make(UsageRecorder::class)), $registry))->run(
            messages: [['role' => 'user', 'content' => 'di hola']],
            model: 'claude-haiku-5-5',
            session: ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]),
            context: ToolContext::make(),
            tools: $registry->definitions(),
        );
    }

    public function test_the_next_call_of_the_run_gets_the_turn_as_the_model_wrote_it(): void
    {
        Http::fakeSequence()
            ->push(['content' => self::TURN, 'usage' => [], 'stop_reason' => 'tool_use'], 200)
            ->push(['content' => [['type' => 'text', 'text' => 'Dijiste hola.']], 'usage' => [], 'stop_reason' => 'end_turn'], 200);

        $this->runLoop();

        $second = Http::recorded()[1][0]->data()['messages'];

        $this->assertSame('assistant', $second[1]['role']);
        $this->assertSame(self::TURN, $second[1]['content']);
    }

    public function test_the_thinking_is_never_stored(): void
    {
        Http::fakeSequence()
            ->push(['content' => self::TURN, 'usage' => [], 'stop_reason' => 'tool_use'], 200)
            ->push(['content' => [['type' => 'text', 'text' => 'Dijiste hola.']], 'usage' => [], 'stop_reason' => 'end_turn'], 200);

        $this->runLoop();

        foreach (ChatMessage::all() as $message) {
            $this->assertStringNotContainsString('sig-1', json_encode($message->metadata).$message->content);
        }
    }

    public function test_a_turn_without_thinking_is_rebuilt_as_before(): void
    {
        Http::fakeSequence()
            ->push(['content' => [self::TURN[1]], 'usage' => [], 'stop_reason' => 'tool_use'], 200)
            ->push(['content' => [['type' => 'text', 'text' => 'Dijiste hola.']], 'usage' => [], 'stop_reason' => 'end_turn'], 200);

        $this->runLoop();

        $assistant = Http::recorded()[1][0]->data()['messages'][1]['content'];

        $this->assertSame('tool_use', $assistant[0]['type']);
        $this->assertCount(1, $assistant);
    }

    public function test_openai_never_sees_it(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']], 'usage' => []], 200)]);

        $this->app->make(OpenAiClient::class)->chat([
            ['role' => 'user', 'content' => 'di hola'],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'echo_tool', 'arguments' => '{}']]], 'provider_blocks' => self::TURN],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => '{}'],
        ], 'gpt-4o-mini');

        $this->assertArrayNotHasKey('provider_blocks', Http::recorded()[0][0]->data()['messages'][1]);
    }
}
