<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\AgentLoop;
use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Response;
use EduLazaro\Laragents\Testing\FakeChatClient;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use EduLazaro\Laragents\Tools\ToolContext;
use EduLazaro\Laragents\Tools\ToolRegistry;
use Illuminate\Support\Facades\Http;

/**
 * Which words each source backs.
 *
 * A cited answer from Anthropic comes split at the citations. Joined into one string, with
 * only a title and a quote kept per citation, nothing said which sentence a source backed
 * or on which page, and a RAG screen had to call the API without Laragents.
 */
class CitationsTest extends TestCase
{
    private const PAGE = [
        'type' => 'page_location',
        'cited_text' => 'Mileage is paid at 0.26 EUR per km',
        'document_index' => 1,
        'document_title' => 'Travel policy',
        'start_page_number' => 3,
        'end_page_number' => 3,
    ];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.anthropic.api_key', 'test-key');
    }

    private function answer(array $blocks): Response
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => $blocks,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            'stop_reason' => 'end_turn',
        ], 200)]);

        return $this->app->make(AnthropicClient::class)->chat([['role' => 'user', 'content' => 'How is mileage paid?']], 'claude-haiku-5-5');
    }

    public function test_a_cited_answer_keeps_its_pieces_and_where_each_comes_from(): void
    {
        $response = $this->answer([
            ['type' => 'text', 'text' => 'Mileage is paid at '],
            ['type' => 'text', 'text' => '0.26 EUR per km', 'citations' => [self::PAGE]],
            ['type' => 'text', 'text' => ' with your own car.'],
        ]);

        $this->assertSame('Mileage is paid at 0.26 EUR per km with your own car.', $response->content);
        $this->assertSame([
            ['text' => 'Mileage is paid at ', 'citations' => []],
            ['text' => '0.26 EUR per km', 'citations' => [self::PAGE]],
            ['text' => ' with your own car.', 'citations' => []],
        ], $response->segments);

        // The flat list names the document now, not only a web page.
        $this->assertSame([['title' => 'Travel policy', 'text' => 'Mileage is paid at 0.26 EUR per km']], $response->citations);
    }

    public function test_an_answer_that_cites_nothing_has_no_segments(): void
    {
        $response = $this->answer([['type' => 'text', 'text' => 'I could not find it.']]);

        $this->assertSame([], $response->segments);
        $this->assertFalse($response->hasCitations());
    }

    public function test_search_result_blocks_go_to_anthropic_as_they_are(): void
    {
        $block = [
            'type' => 'search_result',
            'source' => 'travel-policy.pdf#3',
            'title' => 'Travel policy',
            'content' => [['type' => 'text', 'text' => 'Mileage is paid at 0.26 EUR per km']],
            'citations' => ['enabled' => true],
        ];

        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']], 'usage' => [], 'stop_reason' => 'end_turn'], 200)]);

        $this->app->make(AnthropicClient::class)->chat([['role' => 'user', 'content' => [$block, ['type' => 'text', 'text' => 'How is mileage paid?']]]], 'claude-haiku-5-5');

        $sent = Http::recorded()->first()[0]->data()['messages'][0]['content'][0];

        $this->assertSame($block, $sent);
    }

    public function test_the_loop_hands_back_the_citations_and_the_pieces(): void
    {
        $chat = FakeChatClient::bind()->reply(new Response(
            content: '0.26 EUR per km',
            citations: [['title' => 'Travel policy', 'text' => 'Mileage is paid at 0.26 EUR per km']],
            segments: [['text' => '0.26 EUR per km', 'citations' => [self::PAGE]]],
        ));

        $response = (new AgentLoop($chat, new ToolRegistry()))->run(
            messages: [['role' => 'user', 'content' => 'How is mileage paid?']],
            model: 'claude-haiku-5-5',
            session: ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]),
            context: ToolContext::make(),
        );

        $this->assertSame([['title' => 'Travel policy', 'text' => 'Mileage is paid at 0.26 EUR per km']], $response->citations);
        $this->assertSame([['text' => '0.26 EUR per km', 'citations' => [self::PAGE]]], $response->segments);
    }
}
