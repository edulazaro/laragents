<?php

namespace EduLazaro\Laragents\Tests\Live;

use EduLazaro\Laragents\AgentLoop;
use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Clients\OpenAiClient;
use EduLazaro\Laragents\Contracts\ChatClient;
use EduLazaro\Laragents\Contracts\UsageRecorder;
use EduLazaro\Laragents\HistoryCompressor;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\DealTool;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use EduLazaro\Laragents\Tools\ToolContext;
use EduLazaro\Laragents\Tools\ToolRegistry;
use Illuminate\Support\Facades\Queue;

/**
 * A kept tool call, sent to the real providers, crossing from one to the other.
 *
 * The feature tests check the shape and the fake client accepts anything, which is how a
 * first version that sent the result as a bare `tool` message passed every test and would
 * have been rejected by both providers. This is the check that cannot be faked.
 *
 * Not in the default suite: it costs money and needs keys. Run it by hand:
 *
 *     LARAGENTS_LIVE_OPENAI_KEY=… LARAGENTS_LIVE_ANTHROPIC_KEY=… vendor/bin/phpunit tests/Live
 *
 * Models from LARAGENTS_LIVE_OPENAI_MODEL and LARAGENTS_LIVE_ANTHROPIC_MODEL, cheap ones by
 * default. A full run is about a dozen short calls.
 */
class PersistentToolLiveTest extends TestCase
{
    private const HAND = ['the tower', 'the star', 'the moon', 'the hermit', 'the sun'];

    private const SYSTEM = 'You are a tarot reader in a test. Be terse.';

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('LARAGENTS_LIVE_OPENAI_KEY') || ! getenv('LARAGENTS_LIVE_ANTHROPIC_KEY')) {
            $this->markTestSkipped('Needs LARAGENTS_LIVE_OPENAI_KEY and LARAGENTS_LIVE_ANTHROPIC_KEY.');
        }

        Queue::fake();
    }

    /**
     * @param string $provider
     * @return array{0: ChatClient, 1: string}
     */
    private function provider(string $provider): array
    {
        $usage = $this->app->make(UsageRecorder::class);

        return $provider === 'openai'
            ? [new OpenAiClient($usage, getenv('LARAGENTS_LIVE_OPENAI_KEY')), getenv('LARAGENTS_LIVE_OPENAI_MODEL') ?: 'gpt-4o-mini']
            : [new AnthropicClient($usage, getenv('LARAGENTS_LIVE_ANTHROPIC_KEY')), getenv('LARAGENTS_LIVE_ANTHROPIC_MODEL') ?: 'claude-haiku-4-5'];
    }

    private function registry(): ToolRegistry
    {
        $registry = $this->app->make(ToolRegistry::class);
        $registry->register(new DealTool(self::HAND));

        return $registry;
    }

    private function ask(ChatSession $session, string $text): void
    {
        ChatMessage::create(['session_id' => $session->id, 'role' => 'user', 'content' => $text]);
    }

    /**
     * One turn the way an app runs it: the stored history, then the loop.
     *
     * @param ChatSession $session
     * @param string $provider
     * @return string
     */
    private function turn(ChatSession $session, string $provider): string
    {
        [$client, $model] = $this->provider($provider);
        $registry = $this->registry();

        $history = (new HistoryCompressor($client, $model, tools: $registry))->buildHistory($session->fresh(), self::SYSTEM);

        return (new AgentLoop($client, $registry))->run(
            messages: $history,
            model: $model,
            session: $session,
            context: ToolContext::make([]),
            tools: $registry->definitions(),
        )->content;
    }

    /**
     * Deal with one provider and naming only the first card, then ask the other one for the
     * fifth: the only place it can come from is the kept call.
     *
     * @param string $dealer
     * @param string $reader
     * @return void
     */
    private function dealThenRead(string $dealer, string $reader): void
    {
        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

        $this->ask($session, 'Deal a hand with the deal_cards tool, then reply with the name of the FIRST card only. Do not name any other card.');
        $first = $this->turn($session, $dealer);

        $this->assertSame(1, ChatMessage::where('session_id', $session->id)->where('role', 'tool')->count(), "{$dealer} did not call the tool");
        $this->assertStringNotContainsStringIgnoringCase('sun', $first, 'The dealer named the fifth card, so the test would prove nothing');

        $this->ask($session, 'Which card was in the fifth position of that hand? Reply with its name only. Do not deal again.');
        $fifth = $this->turn($session, $reader);

        // The test tool always deals the same hand, so dealing again would get the answer
        // right without seeing anything. Seen: with the kept call switched off, OpenAI dealt
        // again and passed.
        $this->assertSame(1, ChatMessage::where('session_id', $session->id)->where('role', 'tool')->count(), "{$reader} dealt again, so the test would prove nothing");
        $this->assertStringContainsStringIgnoringCase('sun', $fifth, "{$reader} could not see the hand {$dealer} dealt");
    }

    public function test_openai_deals_and_anthropic_reads(): void
    {
        $this->dealThenRead('openai', 'anthropic');
    }

    public function test_anthropic_deals_and_openai_reads(): void
    {
        $this->dealThenRead('anthropic', 'openai');
    }

    public function test_openai_deals_and_reads(): void
    {
        $this->dealThenRead('openai', 'openai');
    }

    public function test_anthropic_deals_and_reads(): void
    {
        $this->dealThenRead('anthropic', 'anthropic');
    }

    /**
     * Behind the summary the kept call is the first thing after the system prompt, so the
     * conversation the provider gets opens with an assistant turn. Both have to take that.
     *
     * @return void
     */
    public function test_a_call_behind_the_summary_still_reaches_both_providers(): void
    {
        foreach (['openai', 'anthropic'] as $provider) {
            config()->set('laragents.chat.max_history_tokens', 200);
            config()->set('laragents.chat.recent_messages_min', 2);

            $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

            $this->ask($session, 'Deal a hand with the deal_cards tool, then reply with the name of the FIRST card only. Do not name any other card.');
            $this->turn($session, $provider);

            foreach (range(1, 4) as $i) {
                $this->ask($session, str_repeat("Unrelated small talk number {$i}, nothing to do with cards. ", 12));
                ChatMessage::create(['session_id' => $session->id, 'role' => 'assistant', 'content' => str_repeat("Noted, small talk {$i}. ", 12)]);
            }

            $this->ask($session, 'Which card was in the fifth position of the hand you dealt? Reply with its name only. Do not deal again.');
            $fifth = $this->turn($session, $provider);

            $this->assertNotNull($session->fresh()->compressed_summary, 'The history never got compressed, so this proved nothing');
            $this->assertSame(1, ChatMessage::where('session_id', $session->id)->where('role', 'tool')->count(), "{$provider} dealt again, so the test would prove nothing");
            $this->assertStringContainsStringIgnoringCase('sun', $fifth, "{$provider} lost the hand behind the summary");
        }
    }
}
