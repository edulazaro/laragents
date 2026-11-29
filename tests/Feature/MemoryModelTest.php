<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Contracts\ChatClient;
use EduLazaro\Laragents\MemoryDistiller;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use Illuminate\Support\Facades\Http;

/**
 * Which model distils the memories when the config names none.
 *
 * It was `gpt-4o-mini` whatever the client was, so on Claude every distillation failed and
 * nothing was ever remembered.
 */
class MemoryModelTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.openai.api_key', 'test-key');
        $app['config']->set('laragents.anthropic.api_key', 'test-key');
        $app['config']->set('laragents.memory.min_messages', 2);
        $app['config']->set('laragents.memory.model', null);
    }

    private function chat(): ChatSession
    {
        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

        foreach ([['user', 'the bank still has not replied'], ['assistant', 'noted, I will chase it']] as [$role, $content]) {
            ChatMessage::create(['session_id' => $session->id, 'role' => $role, 'content' => $content]);
        }

        return $session;
    }

    public function test_on_anthropic_it_distils_with_a_model_anthropic_serves(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => json_encode(['everyone' => [], 'actor' => []])]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
            'stop_reason' => 'end_turn',
        ], 200)]);
        $this->app->bind(ChatClient::class, AnthropicClient::class);

        $this->app->make(MemoryDistiller::class)->distil($this->chat());

        $this->assertSame('claude-haiku-5-5', Http::recorded()->first()[0]->data()['model']);
    }

    public function test_on_openai_it_keeps_the_cheap_openai_model(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['everyone' => [], 'actor' => []])], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10],
        ], 200)]);

        $this->app->make(MemoryDistiller::class)->distil($this->chat());

        $this->assertSame('gpt-4o-mini', Http::recorded()->first()[0]->data()['model']);
    }
}
