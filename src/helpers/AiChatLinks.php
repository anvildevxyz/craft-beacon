<?php

namespace anvildev\beacon\helpers;

use InvalidArgumentException;

/**
 * Builds deep links that open a prompt in an AI chat assistant.
 *
 * Each provider takes the prompt in a query parameter of its "new chat" URL.
 * These URL formats are not official APIs: if a provider changes its format,
 * update only its line in {@see self::PROVIDERS}.
 *
 * @since 1.9.0
 */
final class AiChatLinks
{
    /**
     * Provider handle → URL prefix. The URL-encoded prompt is added at the end.
     */
    public const PROVIDERS = [
        'chatgpt' => 'https://chatgpt.com/?q=',
        'claude' => 'https://claude.ai/new?q=',
        'perplexity' => 'https://www.perplexity.ai/search?q=',
    ];

    /**
     * The `{url}` token in a prompt is replaced with the Markdown export URL.
     */
    private const URL_TOKEN = '{url}';

    /**
     * @throws InvalidArgumentException if the provider is not known.
     */
    public static function url(string $provider, string $prompt): string
    {
        return self::PROVIDERS[self::assertProvider($provider)] . rawurlencode($prompt);
    }

    /**
     * Returns the provider handle in lowercase.
     *
     * @return key-of<self::PROVIDERS>
     * @throws InvalidArgumentException if the provider is not known.
     */
    public static function assertProvider(string $provider): string
    {
        $handle = strtolower($provider);
        if (!isset(self::PROVIDERS[$handle])) {
            throw new InvalidArgumentException(sprintf(
                'Unknown AI chat provider "%s". Use one of: %s.',
                $provider,
                implode(', ', array_keys(self::PROVIDERS)),
            ));
        }

        return $handle;
    }

    /**
     * Puts the Markdown URL into the prompt. A prompt without `{url}` gets the URL at the end.
     */
    public static function prompt(string $template, string $markdownUrl): string
    {
        return str_contains($template, self::URL_TOKEN)
            ? str_replace(self::URL_TOKEN, $markdownUrl, $template)
            : rtrim($template) . ' ' . $markdownUrl;
    }
}
