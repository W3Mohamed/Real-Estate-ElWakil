<?php

namespace App\Tests\Service;

use App\Service\OpenAiAssistantException;
use App\Service\OpenAiAssistantService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class OpenAiAssistantServiceTest extends TestCase
{
    public function testGenerateSqlReturnsTheModelResponse(): void
    {
        $client = new MockHttpClient(new MockResponse(
            json_encode([
                'choices' => [
                    ['message' => ['content' => 'SELECT * FROM bien']],
                ],
            ], JSON_THROW_ON_ERROR),
            ['http_code' => 200],
        ));
        $assistant = new OpenAiAssistantService($client, 'test-api-key', 'test-model');

        self::assertSame('SELECT * FROM bien', $assistant->generateSql('Lister les biens'));
    }

    public function testGenerateSqlReportsAnUnsuccessfulApiResponse(): void
    {
        $client = new MockHttpClient(new MockResponse(
            '{"error":{"message":"Unauthorized"}}',
            ['http_code' => 401],
        ));
        $assistant = new OpenAiAssistantService($client, 'test-api-key', 'test-model');

        $this->expectException(OpenAiAssistantException::class);

        $assistant->generateSql('Lister les biens');
    }
}
