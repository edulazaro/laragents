<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\HistoryCompressor;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * What happens to the older turns when no summary comes back.
 *
 * They used to be marked as summarised anyway: the previous summary was kept, the pointer
 * moved past them, and from the next turn on they were in no replay and in no summary.
 * With Claude that was every compression, because the default summary model was one the
 * Anthropic client does not serve.
 */
class CompressionFailureTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.openai.api_key', 'test-key');
        $app['config']->set('laragents.anthropic.api_key', 'test-key');
        $app['config']->set('laragents.chat.max_history_tokens', 50);
        $app['config']->set('laragents.chat.recent_messages_min', 2);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function longChat(): ChatSession
    {
        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

        foreach (range(1, 4) as $i) {
            ChatMessage::create(['session_id' => $session->id, 'role' => 'user', 'content' => str_repeat("the client is called Marta {$i} ", 10)]);
            ChatMessage::create(['session_id' => $session->id, 'role' => 'assistant', 'content' => str_repeat("noted about Marta {$i} ", 10)]);
        }

        return $session;
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return string
     */
    private function text(array $history): string
    {
        return implode("\n", array_map(fn ($m) => (string) ($m['content'] ?? ''), $history));
    }

    private function openAiAnswers(string $content, string $finishReason = 'stop'): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => $content], 'finish_reason' => $finishReason]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
        ], 200)]);
    }

    public function test_a_failed_summary_leaves_the_turns_pending_and_sends_them(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'boom'], 500)]);
        $session = $this->longChat();

        $history = $this->app->make(HistoryCompressor::class)->buildHistory($session, 'You are helpful.');

        $this->assertNull($session->fresh()->compressed_until_id);
        $this->assertNull($session->fresh()->compressed_summary);
        $this->assertStringContainsString('the client is called Marta 1', $this->text($history));
    }

    public function test_an_empty_or_cut_summary_is_no_summary(): void
    {
        foreach ([['', 'stop'], ['The client is called', 'length']] as [$content, $finishReason]) {
            $this->openAiAnswers($content, $finishReason);
            $session = $this->longChat();

            $history = $this->app->make(HistoryCompressor::class)->buildHistory($session, 'You are helpful.');

            $this->assertNull($session->fresh()->compressed_until_id);
            $this->assertStringContainsString('the client is called Marta 1', $this->text($history));
        }
    }

    public function test_the_next_turn_tries_again_and_folds_them_in(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => 'boom'], 500)
            ->push([
                'choices' => [['message' => ['content' => 'Marta is the client.'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
            ], 200)]);

        $session = $this->longChat();
        $compressor = $this->app->make(HistoryCompressor::class);

        $compressor->buildHistory($session, 'You are helpful.');
        $history = $compressor->buildHistory($session->fresh(), 'You are helpful.');

        $this->assertSame('Marta is the client.', $session->fresh()->compressed_summary);
        $this->assertNotNull($session->fresh()->compressed_until_id);
        $this->assertStringContainsString('Marta is the client.', $this->text($history));
    }

    public function test_anthropic_gets_room_for_the_thinking_unless_told_otherwise(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
            'stop_reason' => 'end_turn',
        ], 200)]);

        $client = $this->app->make(AnthropicClient::class);

        $client->chat([['role' => 'user', 'content' => 'hi']], 'claude-haiku-5-5');
        $client->chat([['role' => 'user', 'content' => 'hi']], 'claude-haiku-5-5', maxTokens: 512);

        [$default, $capped] = array_map(fn ($pair) => $pair[0]->data(), Http::recorded()->all());

        $this->assertSame(16000, $default['max_tokens']);
        $this->assertSame(512, $capped['max_tokens']);
    }
}
