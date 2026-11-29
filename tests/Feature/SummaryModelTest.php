<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Contracts\ChatClient;
use EduLazaro\Laragents\HistoryCompressor;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Which model writes the summary of the older turns.
 *
 * It used to be `gpt-4o-mini` whatever the client was. Sent through the Anthropic client
 * that model does not exist, the call fails, the failure keeps the previous summary, and
 * a long chat on Claude stopped being summarised without anything saying so.
 */
class SummaryModelTest extends TestCase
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

        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'a summary'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
            ], 200),
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => 'a summary']],
                'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
                'stop_reason' => 'end_turn',
            ], 200),
        ]);
    }

    private function longChat(): ChatSession
    {
        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

        foreach (range(1, 4) as $i) {
            ChatMessage::create(['session_id' => $session->id, 'role' => 'user', 'content' => str_repeat("a lot has been said {$i} ", 10)]);
            ChatMessage::create(['session_id' => $session->id, 'role' => 'assistant', 'content' => str_repeat("and answered at length {$i} ", 10)]);
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryRequest(): array
    {
        $this->assertCount(1, Http::recorded());

        return Http::recorded()->first()[0]->data();
    }

    public function test_on_openai_it_keeps_the_cheap_openai_model(): void
    {
        $this->app->make(HistoryCompressor::class)->buildHistory($this->longChat(), 'You are helpful.');

        $this->assertSame('gpt-4o-mini', $this->summaryRequest()['model']);
    }

    public function test_on_anthropic_it_picks_a_model_anthropic_serves(): void
    {
        $this->app->bind(ChatClient::class, AnthropicClient::class);

        $this->app->make(HistoryCompressor::class)->buildHistory($this->longChat(), 'You are helpful.');

        $this->assertSame('claude-haiku-5-5', $this->summaryRequest()['model']);
    }

    public function test_the_config_chooses_the_model_and_the_language(): void
    {
        config()->set('laragents.chat.summary_model', 'claude-sonnet-5-5');
        config()->set('laragents.chat.summary_language', 'Spanish');
        $this->app->bind(ChatClient::class, AnthropicClient::class);

        $this->app->make(HistoryCompressor::class)->buildHistory($this->longChat(), 'You are helpful.');

        $request = $this->summaryRequest();

        $this->assertSame('claude-sonnet-5-5', $request['model']);
        $this->assertStringContainsString('summary in Spanish', json_encode($request['messages'], JSON_UNESCAPED_UNICODE));
    }

    public function test_what_is_passed_wins_over_the_config(): void
    {
        config()->set('laragents.chat.summary_model', 'gpt-4o');

        (new HistoryCompressor($this->app->make(ChatClient::class), model: 'gpt-4.1-mini', language: 'French'))
            ->buildHistory($this->longChat(), 'You are helpful.');

        $request = $this->summaryRequest();

        $this->assertSame('gpt-4.1-mini', $request['model']);
        $this->assertStringContainsString('summary in French', json_encode($request['messages'], JSON_UNESCAPED_UNICODE));
    }
}
