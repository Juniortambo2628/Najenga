<?php

namespace App\Services\Claude;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;
use RuntimeException;

/**
 * Najenga's one way to ask Claude something about an image and get JSON back
 * (floor plans read into rooms, checkpoint photos checked): the Anthropic PHP
 * SDK, the configured model, structured output and the server-side fallback.
 */
class Claude
{
    public function available(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * Ask in words; the answer is JSON matching `$schema`, decoded.
     *
     * @throws RuntimeException with a message a person can read
     */
    public function ask(string $prompt, array $schema, string $effort = 'medium'): array
    {
        return $this->send([['type' => 'text', 'text' => $prompt]], $schema, $effort);
    }

    /**
     * Ask about one image; the answer is JSON matching `$schema`, decoded.
     *
     * @throws RuntimeException with a message a person can read
     */
    public function askAboutImage(string $image, string $mediaType, string $prompt, array $schema, string $effort = 'medium'): array
    {
        return $this->send([
            ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mediaType, 'data' => base64_encode($image)]],
            ['type' => 'text', 'text' => $prompt],
        ], $schema, $effort);
    }

    /** @param  list<array<string, mixed>>  $content  the user message's blocks */
    private function send(array $content, array $schema, string $effort): array
    {
        if (! $this->available()) {
            throw new RuntimeException('This needs an Anthropic API key on the server (ANTHROPIC_API_KEY).');
        }

        $client = new Client(apiKey: config('services.anthropic.key'));

        try {
            $message = $client->beta->messages->create(
                model: config('services.anthropic.model'),
                maxTokens: 16000,
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
                outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                messages: [['role' => 'user', 'content' => $content]],
            );
        } catch (RateLimitException) {
            throw new RuntimeException('Claude is busy right now. Try again in a minute.');
        } catch (APIStatusException $e) {
            throw new RuntimeException("Claude couldn't answer ({$e->getMessage()}).");
        } catch (APIConnectionException) {
            throw new RuntimeException("Couldn't reach Claude. Try again in a minute.");
        }

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Claude declined to answer this.');
        }

        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text;
            }
        }
        $data = $json !== null ? json_decode($json, true) : null;
        if (! is_array($data)) {
            throw new RuntimeException("Claude's answer couldn't be read. Try again.");
        }

        return $data;
    }
}
