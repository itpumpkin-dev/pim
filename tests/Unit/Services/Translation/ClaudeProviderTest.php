<?php

namespace Tests\Unit\Services\Translation;

use App\Services\Translation\Providers\ClaudeProvider;
use App\Services\Translation\TranslationProviderRegistry;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

class ClaudeProviderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    private function provider(Response ...$responses): ClaudeProvider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new ClaudeProvider(new GuzzleClient(['handler' => $stack]));
    }

    /** @param array<string, mixed> $overrides */
    private function message(string $text, array $overrides = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(array_merge([
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ], $overrides)));
    }

    private function sentBody(): array
    {
        return json_decode((string) $this->sent[0]['request']->getBody(), true);
    }

    public function test_translates_a_batch_in_order(): void
    {
        $provider = $this->provider($this->message('{"translations":["สวัสดี","โลก xph0ph"]}'));

        $result = $provider->translateBatch(['Hello', 'World xph0ph'], 'en', 'th', ['api_key' => 'sk-ant-test']);

        $this->assertSame(['สวัสดี', 'โลก xph0ph'], $result);

        $request = $this->sent[0]['request'];
        $this->assertSame('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('Bearer sk-ant-test', $request->getHeaderLine('Authorization'));

        $body = $this->sentBody();
        $this->assertSame(ClaudeProvider::DEFAULT_MODEL, $body['model']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertStringContainsString('"texts":["Hello","World xph0ph"]', $body['messages'][0]['content']);
    }

    public function test_uses_the_configured_model(): void
    {
        $provider = $this->provider($this->message('{"translations":["สวัสดี"]}'));

        $provider->translateBatch(['Hello'], 'en', 'th', ['api_key' => 'k', 'model' => 'claude-haiku-5-5']);

        $this->assertSame('claude-haiku-5-5', $this->sentBody()['model']);
    }

    public function test_rejects_a_reply_with_the_wrong_number_of_items(): void
    {
        $provider = $this->provider($this->message('{"translations":["สวัสดี"]}'));

        $this->expectExceptionMessage('unexpected response shape');
        $provider->translateBatch(['Hello', 'World'], 'en', 'th', ['api_key' => 'k']);
    }

    public function test_reports_a_refusal(): void
    {
        $provider = $this->provider($this->message('', [
            'content' => [],
            'stop_reason' => 'refusal',
            'stop_details' => ['type' => 'refusal', 'category' => null, 'explanation' => 'policy'],
        ]));

        $this->expectExceptionMessage('declined');
        $provider->translateBatch(['Hello'], 'en', 'th', ['api_key' => 'k']);
    }

    public function test_reports_an_api_error(): void
    {
        $provider = $this->provider(new Response(401, ['Content-Type' => 'application/json'], json_encode([
            'type' => 'error',
            'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key'],
        ])));

        $this->expectExceptionMessage('Claude API error');
        $provider->translateBatch(['Hello'], 'en', 'th', ['api_key' => 'bad']);
    }

    public function test_requires_an_api_key(): void
    {
        $this->expectExceptionMessage('missing its API key');
        (new ClaudeProvider())->translateBatch(['Hello'], 'en', 'th', []);
    }

    public function test_empty_batch_makes_no_request(): void
    {
        $this->assertSame([], $this->provider()->translateBatch([], 'en', 'th', ['api_key' => 'k']));
        $this->assertSame([], $this->sent);
    }

    public function test_model_options_and_registry(): void
    {
        $values = array_column((new ClaudeProvider())->fetchOptions('model', []), 'value');
        $this->assertContains('claude-opus-5-5', $values);
        $this->assertSame([], (new ClaudeProvider())->fetchOptions('api_key', []));

        $this->assertInstanceOf(ClaudeProvider::class, TranslationProviderRegistry::resolve('claude'));
        $this->assertSame('Claude (Anthropic)', TranslationProviderRegistry::schema()['claude']['label']);
    }
}
