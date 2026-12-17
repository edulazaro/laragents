<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\HistoryCompressor;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * An exchange still running stays out of the summary, however many turns it has.
 *
 * Only the last few turns used to be safe. A reading in two parts with questions in between
 * outgrew them, and the first half could be folded into a summary while the second was still
 * being written on top of it.
 */
class KeepFromTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.openai.api_key', 'test-key');
        $app['config']->set('laragents.chat.max_history_tokens', 50);
        $app['config']->set('laragents.chat.recent_messages_min', 2);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'Earlier: Marta asked about work.'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
        ], 200)]);
    }

    /**
     * Eight turns: four before the running exchange and four inside it.
     *
     * @return array{0: ChatSession, 1: int}
     */
    private function chat(): array
    {
        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);
        $start = null;

        foreach (range(1, 8) as $i) {
            $message = ChatMessage::create([
                'session_id' => $session->id,
                'role' => $i % 2 ? 'user' : 'assistant',
                'content' => str_repeat("turn {$i} ", 20),
            ]);
            $start ??= $i === 5 ? $message->id : null;
        }

        return [$session, $start];
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return string
     */
    private function text(array $history): string
    {
        return implode("\n", array_map(fn ($m) => (string) ($m['content'] ?? ''), $history));
    }

    public function test_everything_from_the_given_message_goes_verbatim(): void
    {
        [$session, $start] = $this->chat();

        $history = $this->app->make(HistoryCompressor::class)->buildHistory($session, 'You are helpful.', keepFrom: $start);
        $text = $this->text($history);

        foreach (range(5, 8) as $i) {
            $this->assertStringContainsString("turn {$i} ", $text);
        }

        // What came before was summarised, and only that.
        $this->assertStringContainsString('Earlier: Marta asked about work.', $text);
        $this->assertStringNotContainsString('turn 1 ', $text);
        $this->assertSame($start - 1, $session->fresh()->compressed_until_id);
    }

    public function test_without_it_only_the_recent_turns_are_safe(): void
    {
        [$session] = $this->chat();

        $text = $this->text($this->app->make(HistoryCompressor::class)->buildHistory($session, 'You are helpful.'));

        $this->assertStringNotContainsString('turn 5 ', $text);
        $this->assertStringContainsString('turn 7 ', $text);
        $this->assertStringContainsString('turn 8 ', $text);
    }
}
