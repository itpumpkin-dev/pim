<?php

namespace App\Services\Translation\Providers;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use App\Services\Translation\HasDynamicCredentialOptions;
use App\Services\Translation\TranslationProviderInterface;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;

/**
 * Claude (Anthropic Messages API) as a translation engine. Like Ollama it is a
 * general LLM, not an MT endpoint, so the batch goes out as one JSON array and
 * comes back through structured outputs (a JSON schema the API enforces), which
 * keeps the reply parseable without scraping prose.
 */
class ClaudeProvider implements TranslationProviderInterface, HasDynamicCredentialOptions
{
    public const DEFAULT_MODEL = 'claude-opus-5-5';

    /** offered in the Model dropdown */
    private const KNOWN_MODELS = [
        'claude-opus-5-5' => 'Claude Opus 5.5 — best quality ($4 / $20 per 1M tokens)',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 — balanced ($2 / $10 per 1M tokens)',
        'claude-haiku-5-5' => 'Claude Haiku 5.5 — fastest, cheapest ($0.10 / $0.50 per 1M tokens)',
    ];

    private const SYSTEM_PROMPT = <<<'PROMPT'
        You are a translation engine for a product information management system: product names, descriptions, attribute values and UI labels for an online store.
        Translate every string you are given into the target language, keeping the meaning, tone and formatting of the source.
        - Return one translation per input string, in the same order. Never merge, split, skip or reorder items.
        - Keep HTML tags, line breaks, numbers, units, SKUs, model codes and brand names exactly as they are.
        - Tokens of the form xph<number>ph (for example xph0ph) are placeholders: copy them through unchanged.
        - If a string is already in the target language, or has nothing to translate, return it unchanged.
        PROMPT;

    /** seconds; a large batch on a big model can take a while */
    private const TIMEOUT = 180;

    public function __construct(private ?ClientInterface $transporter = null) {}

    public function translateBatch(array $texts, string $sourceLocale, string $targetLocale, array $credentials): array
    {
        if ($texts === []) {
            return [];
        }

        $apiKey = $credentials['api_key'] ?? null;
        if (blank($apiKey)) {
            throw new \RuntimeException('Claude provider is missing its API key.');
        }

        $model = filled($credentials['model'] ?? null) ? (string) $credentials['model'] : self::DEFAULT_MODEL;
        $texts = array_values($texts);

        try {
            $message = $this->client((string) $apiKey)->messages->create(
                model: $model,
                maxTokens: 16000,
                system: self::SYSTEM_PROMPT,
                messages: [[
                    'role' => 'user',
                    'content' => sprintf(
                        "Translate from \"%s\" to \"%s\". There are %d strings.\n\n%s",
                        $sourceLocale,
                        $targetLocale,
                        count($texts),
                        json_encode(['texts' => $texts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ),
                ]],
                outputConfig: [
                    'format' => [
                        'type' => 'json_schema',
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'translations' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                            'required' => ['translations'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
            );
        } catch (APIException $e) {
            throw new \RuntimeException('Claude API error: ' . $e->getMessage(), 0, $e);
        }

        if ($message->stopReason === 'refusal') {
            $explanation = $message->stopDetails?->explanation;
            throw new \RuntimeException('Claude declined to translate this batch' . ($explanation ? ': ' . $explanation : '.'));
        }

        if ($message->stopReason === 'max_tokens') {
            throw new \RuntimeException('Claude ran out of output tokens — translate fewer strings per batch.');
        }

        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text;
                break;
            }
        }

        $translated = json_decode((string) $json, true)['translations'] ?? null;

        if (! is_array($translated) || count($translated) !== count($texts)) {
            throw new \RuntimeException('Claude returned an unexpected response shape.');
        }

        return array_map(fn ($value) => (string) $value, $translated);
    }

    public static function credentialFields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API Key (sk-ant-…)', 'type' => 'password', 'required' => true],
            ['key' => 'model', 'label' => 'Model (default ' . self::DEFAULT_MODEL . ')', 'type' => 'text', 'required' => false, 'dynamic' => true],
        ];
    }

    public static function label(): string
    {
        return 'Claude (Anthropic)';
    }

    /**
     * The current models. A fixed list rather than a live /v1/models call: the form
     * would have to send the API key in the request's query string to list them.
     * Any other model id can still be typed into the field.
     */
    public function fetchOptions(string $fieldKey, array $credentials): array
    {
        if ($fieldKey !== 'model') {
            return [];
        }

        return collect(self::KNOWN_MODELS)
            ->map(fn (string $label, string $id) => ['value' => $id, 'label' => $label])
            ->values()
            ->all();
    }

    private function client(string $apiKey): Client
    {
        return new Client(
            apiKey: $apiKey,
            requestOptions: [
                'transporter' => $this->transporter ?? new GuzzleClient(['timeout' => self::TIMEOUT]),
            ],
        );
    }
}
