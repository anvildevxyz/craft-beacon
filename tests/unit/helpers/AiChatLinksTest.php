<?php

namespace anvildev\beacon\tests\unit\helpers;

use anvildev\beacon\helpers\AiChatLinks;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AiChatLinksTest extends TestCase
{
    private const PROMPT = 'Read https://example.com/blog/post.md?a=1&b=2 and summarize it.';
    private const ENCODED = 'Read%20https%3A%2F%2Fexample.com%2Fblog%2Fpost.md%3Fa%3D1%26b%3D2%20and%20summarize%20it.';

    #[DataProvider('providers')]
    public function testBuildsProviderUrlWithEncodedPrompt(string $provider, string $expectedPrefix): void
    {
        $this->assertSame($expectedPrefix . self::ENCODED, AiChatLinks::url($provider, self::PROMPT));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function providers(): array
    {
        return [
            'chatgpt' => ['chatgpt', 'https://chatgpt.com/?q='],
            'claude' => ['claude', 'https://claude.ai/new?q='],
            'perplexity' => ['perplexity', 'https://www.perplexity.ai/search?q='],
        ];
    }

    public function testProviderHandleIgnoresCase(): void
    {
        $this->assertSame('https://chatgpt.com/?q=' . self::ENCODED, AiChatLinks::url('ChatGPT', self::PROMPT));
        $this->assertSame('claude', AiChatLinks::assertProvider('CLAUDE'));
    }

    public function testEveryProviderHasAnHttpsPrefixThatEndsWithTheQueryParameter(): void
    {
        foreach (AiChatLinks::PROVIDERS as $handle => $prefix) {
            $this->assertMatchesRegularExpression('/^[a-z]+$/', $handle);
            $this->assertStringStartsWith('https://', $prefix);
            $this->assertStringEndsWith('=', $prefix);
        }
    }

    public function testUnknownProviderThrowsAndNamesTheKnownOnes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('chatgpt, claude, perplexity');
        AiChatLinks::url('gemini', self::PROMPT);
    }

    public function testPromptReplacesEveryUrlToken(): void
    {
        $this->assertSame(
            'See https://x.test/a.md — and again https://x.test/a.md',
            AiChatLinks::prompt('See {url} — and again {url}', 'https://x.test/a.md'),
        );
    }

    public function testPromptWithoutTokenGetsTheUrlAtTheEnd(): void
    {
        $this->assertSame('Explain this page: https://x.test/a.md', AiChatLinks::prompt('Explain this page: ', 'https://x.test/a.md'));
    }
}
