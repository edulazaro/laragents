<?php

namespace EduLazaro\Laragents\Tests\Feature;

use EduLazaro\Laragents\AgentLoop;
use EduLazaro\Laragents\Clients\AnthropicClient;
use EduLazaro\Laragents\Contracts\UsageRecorder;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tests\Fixtures\Owner;
use EduLazaro\Laragents\Tests\TestCase;
use EduLazaro\Laragents\Tools\ToolContext;
use EduLazaro\Laragents\Tools\ToolRegistry;
use Illuminate\Support\Facades\Http;

/**
 * Pictures and PDFs on Anthropic.
 *
 * A message whose content was a list of parts went out encoded as JSON, so the model got
 * the base64 as text and never saw the file.
 */
class ContentPartsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            \EduLazaro\Laranon\LaranonServiceProvider::class,
            ...parent::getPackageProviders($app),
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laragents.anthropic.api_key', 'test-key');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
            'stop_reason' => 'end_turn',
        ], 200)]);
    }

    /**
     * @param array<int, array<string, mixed>> $parts
     * @return array<int, array<string, mixed>>
     */
    private function sentParts(array $parts): array
    {
        $this->app->make(AnthropicClient::class)->chat([['role' => 'user', 'content' => $parts]], 'claude-haiku-5-5');

        // The prompt cache marks the last block; that is caching, not translation.
        return array_map(function (array $block) {
            unset($block['cache_control']);

            return $block;
        }, Http::recorded()->last()[0]->data()['messages'][0]['content']);
    }

    public function test_openai_parts_become_anthropic_blocks(): void
    {
        $sent = $this->sentParts([
            ['type' => 'text', 'text' => 'Read the invoice.'],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,AAAA']],
            ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/photo.png']],
            ['type' => 'file', 'file' => ['filename' => 'invoice.pdf', 'file_data' => 'data:application/pdf;base64,JVBERi0=']],
        ]);

        $this->assertSame(['type' => 'text', 'text' => 'Read the invoice.'], $sent[0]);
        $this->assertSame(['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'AAAA']], $sent[1]);
        $this->assertSame(['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/photo.png']], $sent[2]);
        $this->assertSame(['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => 'JVBERi0=']], $sent[3]);
    }

    public function test_a_block_already_in_anthropic_shape_goes_as_it_is(): void
    {
        $document = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => 'JVBERi0='], 'citations' => ['enabled' => true]];

        $this->assertSame([$document], $this->sentParts([$document]));
    }

    public function test_an_openai_file_id_is_refused_rather_than_sent_as_nothing(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->sentParts([['type' => 'file', 'file' => ['file_id' => 'file-abc']]]);
    }

    public function test_the_text_of_a_message_sent_as_parts_is_redacted_too(): void
    {
        config(['laragents.privacy.enabled' => true]);

        $session = ChatSession::create(['tenant_type' => 'firm', 'tenant_id' => Owner::create()->id]);

        (new AgentLoop(new AnthropicClient($this->app->make(UsageRecorder::class)), new ToolRegistry()))->run(
            messages: [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Escribe a Juan Pérez, DNI 12345678Z.'],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,AAAA']],
            ]]],
            model: 'claude-haiku-5-5',
            session: $session,
            context: ToolContext::make(),
        );

        $sent = Http::recorded()->last()[0]->data()['messages'][0]['content'];

        $this->assertStringNotContainsString('12345678Z', $sent[0]['text'], 'the ID left the building');
        $this->assertSame('AAAA', $sent[1]['source']['data'], 'the picture goes as it is');
    }
}
