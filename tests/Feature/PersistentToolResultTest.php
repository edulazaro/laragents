<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\AgentLoop;
use EduLazaro\Laragents\HistoryCompressor;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Response;
use EduLazaro\Laragents\Testing\FakeChatClient;
use EduLazaro\Laragents\Tests\Fixtures\DealTool;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\Fixtures\SearchTool;
use EduLazaro\Laragents\Tests\TestCase;
use EduLazaro\Laragents\Tools\ToolContext;
use EduLazaro\Laragents\Tools\ToolRegistry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * A tool whose result is the subject keeps it, and the rest of the plumbing still does not.
 *
 * The history leaves tool results out, and for most tools that is right: a search, a lookup,
 * an API call belong to the turn that produced them. But some tools produce the thing being
 * talked ABOUT, and the model names part of it in one message and discusses the rest in the
 * next. With the result gone it only knows what it happened to write down, and it does not
 * say so: it fills the gap in, plausibly.
 *
 * Seen in production on a ten-card tarot spread: the first five positions read correctly and
 * the last five invented, twice in the same conversation, and the person reading it noticed
 * before anybody else did.
 *
 * The shape is checked here and the providers accepting it in `tests/Live`, because the fake
 * client accepts anything: a first version sent the result as a bare `tool` message, every
 * test here was green, and both OpenAI and Anthropic reject that.
 */
class PersistentToolResultTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'a summary of the older turns'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
        ], 200)]);
    }

    private function chat(): ChatSession
    {
        return ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);
    }

    private function say(ChatSession $session, string $role, string $content): void
    {
        ChatMessage::create(['session_id' => $session->id, 'role' => $role, 'content' => $content]);
    }

    /**
     * An assistant turn calling tools and their results, stored the way AgentLoop stores them.
     *
     * @param ChatSession $session
     * @param array<string, array{0: string, 1: string}> $calls Call id => [tool name, result].
     * @param string $prose What the assistant said alongside the calls.
     * @return void
     */
    private function callTools(ChatSession $session, array $calls, string $prose = ''): void
    {
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => $prose,
            'metadata' => ['tool_calls' => array_map(
                fn (string $id) => ['id' => $id, 'type' => 'function', 'function' => ['name' => $calls[$id][0], 'arguments' => '{}']],
                array_keys($calls),
            )],
        ]);

        foreach ($calls as $id => [$tool, $result]) {
            ChatMessage::create([
                'session_id' => $session->id,
                'role' => 'tool',
                'content' => $result,
                'metadata' => ['tool_name' => $tool, 'tool_call_id' => $id],
            ]);
        }
    }

    /**
     * @param ChatSession $session
     * @return array<int, array<string, mixed>>
     */
    private function history(ChatSession $session): array
    {
        $registry = $this->app->make(ToolRegistry::class);
        $registry->register(new DealTool());
        $registry->register(new SearchTool());

        return $this->app->make(HistoryCompressor::class)->buildHistory($session->fresh(), 'You are helpful.');
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return string
     */
    private function text(array $history): string
    {
        return implode("\n", array_map(fn ($m) => (string) ($m['content'] ?? ''), $history));
    }

    private function longTurns(ChatSession $session, int $count, string $tag): void
    {
        foreach (range(1, $count) as $i) {
            $this->say($session, 'user', str_repeat("a lot has been said here {$tag}{$i} ", 10));
            $this->say($session, 'assistant', str_repeat("and answered at length {$tag}{$i} ", 10));
        }
    }

    public function test_the_result_goes_back_as_the_call_and_its_answer(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'read me');
        $this->callTools($session, ['call_1' => ['deal_cards', '{"cards":["the tower","the star","the moon"]}']]);
        $this->say($session, 'assistant', 'The tower first.');
        $this->say($session, 'user', 'go on');

        $history = $this->history($session);

        // The pair, in its place: a result with no call before it is rejected by OpenAI, and
        // Anthropic wants a `tool_use` with the same id.
        $this->assertSame(['system', 'user', 'assistant', 'tool', 'assistant', 'user'], array_column($history, 'role'));
        $this->assertSame('call_1', $history[2]['tool_calls'][0]['id']);
        $this->assertSame('deal_cards', $history[2]['tool_calls'][0]['function']['name']);
        $this->assertSame('call_1', $history[3]['tool_call_id']);
        $this->assertStringContainsString('the moon', $history[3]['content']);
    }

    public function test_the_rest_of_the_plumbing_still_does_not(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'look it up');
        $this->callTools($session, ['call_1' => ['search_tool', '{"results":["a stale search result"]}']]);
        $this->say($session, 'assistant', 'Here is what I found.');

        $history = $this->history($session);

        // The default has not moved: replaying a search turn after turn is how a loop starts
        // re-reading its own plumbing, which is why this was excluded in the first place.
        $this->assertSame(['system', 'user', 'assistant'], array_column($history, 'role'));
        $this->assertStringNotContainsString('a stale search result', $this->text($history));
    }

    public function test_a_turn_that_also_called_another_tool_sends_only_the_kept_call(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'deal and look it up');
        $this->callTools($session, [
            'call_deal' => ['deal_cards', '{"cards":["the moon"]}'],
            'call_search' => ['search_tool', '{"results":["a stale search result"]}'],
        ]);
        $this->say($session, 'assistant', 'Done.');

        $history = $this->history($session);

        // Sending the search call without its result is a call nobody answered, and OpenAI
        // rejects that too.
        $this->assertSame(['call_deal'], array_column($history[2]['tool_calls'], 'id'));
        $this->assertSame(['system', 'user', 'assistant', 'tool', 'assistant'], array_column($history, 'role'));
        $this->assertStringNotContainsString('a stale search result', $this->text($history));
    }

    public function test_a_result_whose_call_cannot_be_found_is_left_out(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'read me');
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'tool',
            'content' => '{"cards":["the moon"]}',
            'metadata' => ['tool_name' => 'deal_cards', 'tool_call_id' => 'call_orphan'],
        ]);
        $this->say($session, 'assistant', 'The moon.');

        // Sent on its own, it would make the provider reject the whole request.
        $this->assertSame(['system', 'user', 'assistant'], array_column($this->history($session), 'role'));
    }

    public function test_the_assistant_prose_of_the_call_is_not_sent_twice(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'read me');
        $this->callTools($session, ['call_1' => ['deal_cards', '{"cards":["the moon"]}']], 'Let me deal.');
        $this->say($session, 'assistant', 'The moon.');

        $history = $this->history($session);

        $this->assertSame(['system', 'user', 'assistant', 'tool', 'assistant'], array_column($history, 'role'));
        $this->assertSame('Let me deal.', $history[2]['content']);
        $this->assertSame(1, substr_count($this->text($history), 'Let me deal.'));
    }

    public function test_before_any_compression_every_call_goes(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'first question');
        $this->callTools($session, ['call_1' => ['deal_cards', '{"cards":["the hermit"]}']]);
        $this->say($session, 'assistant', 'One reading.');
        $this->say($session, 'user', 'second question');
        $this->callTools($session, ['call_2' => ['deal_cards', '{"cards":["the moon"]}']]);
        $this->say($session, 'assistant', 'Another reading.');

        $text = $this->text($this->history($session));

        $this->assertStringContainsString('the hermit', $text);
        $this->assertStringContainsString('the moon', $text);
    }

    public function test_behind_the_window_only_the_latest_of_each_tool_stays(): void
    {
        config()->set('laragents.chat.max_history_tokens', 50);
        config()->set('laragents.chat.recent_messages_min', 2);

        $session = $this->chat();

        $this->say($session, 'user', 'first question');
        $this->callTools($session, ['call_1' => ['deal_cards', '{"cards":["the hermit"]}']]);
        $this->longTurns($session, 3, 'a');
        $this->callTools($session, ['call_2' => ['deal_cards', '{"cards":["the moon"]}']]);
        $this->longTurns($session, 3, 'b');

        $history = $this->history($session);
        $text = $this->text($history);

        // Never summarised, and the old hand DROPPED rather than folded into the summary: by
        // then it is no longer the subject, and leaving it out invents nothing.
        $this->assertNotNull($session->fresh()->compressed_summary);
        $this->assertStringContainsString('the moon', $text);
        $this->assertStringNotContainsString('the hermit', $text);

        // It goes right after the summary, before the recent turns it came before.
        $this->assertSame(['system', 'system', 'assistant', 'tool', 'user', 'assistant'], array_column($history, 'role'));

        // Its prose, if it had any, is in the summary already.
        $this->assertNull($history[2]['content']);
    }

    public function test_a_kept_result_never_reaches_the_summary(): void
    {
        config()->set('laragents.chat.max_history_tokens', 50);
        config()->set('laragents.chat.recent_messages_min', 2);

        $session = $this->chat();

        $this->say($session, 'user', 'read me');
        $this->callTools($session, ['call_1' => ['deal_cards', '{"cards":["the tower","the star","the moon"]}']]);
        $this->longTurns($session, 4, 'a');

        $this->history($session);

        // A summary written by a model is exactly where a hand of cards loses a card.
        Http::assertSent(fn ($request) => ! str_contains($request->body(), 'the moon'));
    }

    public function test_with_nothing_new_to_fold_in_it_does_not_compress_again(): void
    {
        config()->set('laragents.chat.max_history_tokens', 50);
        config()->set('laragents.chat.recent_messages_min', 4);

        $session = $this->chat();

        $this->say($session, 'user', 'read me');
        $this->callTools($session, ['call_1' => ['deal_cards', json_encode(['cards' => array_fill(0, 100, 'the moon')])]]);
        $this->say($session, 'assistant', 'A long hand.');

        $history = $this->history($session);

        // Over the budget because of the kept result alone, and nothing older to summarise:
        // compressing would only re-summarise the summary, a paid call on every turn.
        Http::assertNothingSent();
        $this->assertNull($session->fresh()->compressed_summary);
        $this->assertSame(['system', 'user', 'assistant', 'tool', 'assistant'], array_column($history, 'role'));
    }

    public function test_without_a_persistent_tool_nothing_changes(): void
    {
        $session = $this->chat();

        $this->say($session, 'user', 'hello');
        $this->callTools($session, ['call_1' => ['search_tool', '{"results":[]}']]);

        $registry = $this->app->make(ToolRegistry::class);
        $registry->register(new SearchTool());

        $roles = array_column(
            $this->app->make(HistoryCompressor::class)->buildHistory($session->fresh(), 'You are helpful.'),
            'role',
        );

        $this->assertSame(['system', 'user'], $roles);
    }

    /**
     * @param DealTool|SearchTool $tool
     * @return void
     */
    private function runOnce(DealTool|SearchTool $tool): void
    {
        $client = (new FakeChatClient())
            ->reply(new Response(toolCalls: [[
                'id' => 'call_1',
                'type' => 'function',
                'function' => ['name' => $tool->name(), 'arguments' => '{"q":"x"}'],
            ]], finishReason: 'tool_calls'))
            ->reply('Done.');

        $registry = new ToolRegistry();
        $registry->register($tool);

        (new AgentLoop($client, $registry))->run(
            messages: [['role' => 'user', 'content' => 'go']],
            model: 'gpt-4o-mini',
            session: $this->chat(),
            context: ToolContext::make([]),
            tools: $registry->definitions(),
        );
    }

    public function test_a_large_persistent_result_is_logged_when_stored(): void
    {
        Log::spy();

        $this->runOnce(new DealTool(array_fill(0, 1000, 'the tower')));

        // A tool that opted in by mistake, like a search, shows up here and not in the bill.
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === 'laragents: persistent tool result is large'
                && $context['tool'] === 'deal_cards')
            ->once();
    }

    public function test_a_small_one_or_a_large_one_that_does_not_persist_is_not(): void
    {
        Log::spy();

        $this->runOnce(new DealTool());

        $search = new SearchTool();
        $search->returns = [['items' => array_fill(0, 1000, 'a long search result')]];
        $this->runOnce($search);

        Log::shouldNotHaveReceived('warning', ['laragents: persistent tool result is large', \Mockery::any()]);
    }
}
