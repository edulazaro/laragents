<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Clients\OpenAiClient;
use EduLazaro\Laragents\Contracts\UsageRecorder;
use EduLazaro\Laragents\Tests\TestCase;
use Illuminate\Support\Facades\Http;

/**
 * Making the provider guarantee the shape of an answer, instead of asking for it in the
 * prompt and hoping.
 *
 * The distiller is why this exists: it asked for JSON in words and cleaned up the reply
 * with a regex, so one stray quote lost the whole window, silently, having already paid
 * for the call.
 */
class StructuredOutputTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.openai.api_key', 'test-key');
        $app['config']->set('laragents.anthropic.api_key', 'test-key');
    }

    private function schema(): array
    {
        return [
            'name' => 'memories',
            'schema' => [
                'type' => 'object',
                'properties' => ['content' => ['type' => 'string']],
                'required' => ['content'],
                'additionalProperties' => false,
            ],
        ];
    }

    public function test_openai_is_told_the_shape_and_told_to_be_strict(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => '{"content":"algo"}'], 'finish_reason' => 'stop']],
            'usage' => [],
        ], 200)]);

        app(OpenAiClient::class)->chat([], 'gpt-4o', schema: $this->schema());

        $sent = Http::recorded()[0][0]->data();

        $this->assertSame('json_schema', $sent['response_format']['type']);
        $this->assertSame('memories', $sent['response_format']['json_schema']['name']);
        $this->assertTrue($sent['response_format']['json_schema']['strict'], 'strict is what makes it binding');
    }

    public function test_anthropic_asks_for_structured_outputs(): void
    {
        // Structured outputs, not a forced tool: Opus 5.5, Sonnet 5.5 and Fable 5.1 and
        // later answer a forced tool_choice with a 400.
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => '{"content":"algo"}']],
            'usage' => [],
            'stop_reason' => 'end_turn',
        ], 200)]);

        $response = app(AnthropicClient::class)->chat([], 'claude-opus-5-5', schema: $this->schema());

        $sent = Http::recorded()[0][0]->data();

        $this->assertSame('json_schema', $sent['output_config']['format']['type']);
        $this->assertSame($this->schema()['schema'], $sent['output_config']['format']['schema']);
        $this->assertArrayNotHasKey('tool_choice', $sent);
        $this->assertArrayNotHasKey('tools', $sent);

        // The answer is the text, read from ->content whichever provider served it.
        $this->assertSame('{"content":"algo"}', $response->content);
        $this->assertSame([], $response->toolCalls);
    }

    public function test_on_anthropic_a_schema_and_tools_go_together(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'echo_tool', 'input' => ['value' => 'hola']]],
            'usage' => [],
            'stop_reason' => 'tool_use',
        ], 200)]);

        $response = app(AnthropicClient::class)->chat(
            [['role' => 'user', 'content' => 'di hola']],
            'claude-haiku-5-5',
            tools: [['type' => 'function', 'function' => ['name' => 'echo_tool', 'description' => 'x', 'parameters' => ['type' => 'object', 'properties' => []]]]],
            schema: $this->schema(),
        );

        $sent = Http::recorded()[0][0]->data();

        $this->assertSame('echo_tool', $sent['tools'][0]['name']);
        $this->assertSame(['type' => 'auto'], $sent['tool_choice']);
        $this->assertSame('json_schema', $sent['output_config']['format']['type']);

        // A call to a real tool is a tool call to run, not the answer.
        $this->assertSame('echo_tool', $response->toolCalls[0]['function']['name']);
        $this->assertSame('', $response->content);
    }

    public function test_without_a_schema_nothing_changes(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'hola'], 'finish_reason' => 'stop']],
            'usage' => [],
        ], 200)]);

        app(OpenAiClient::class)->chat([], 'gpt-4o');

        $this->assertArrayNotHasKey('response_format', Http::recorded()[0][0]->data());
    }
}
