<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;

class DiagnosticsEchoAuthTest extends OAuthFlowTestCase
{
    private function echo(array $headers = []): ResponseInterface
    {
        $request = $this->objectManager->get(ServerRequestFactoryInterface::class)
            ->createServerRequest('GET', self::BASE . '/neos/mcp/diagnostics/echo-auth');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $this->browser->sendRequest($request);
    }

    /**
     * @test
     */
    public function testReportsReceivedHeaderWithoutLoginAndNeverEchoesIt(): void
    {
        $response = $this->echo(['Authorization' => 'Bearer test-secret-value']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['authorizationHeaderReceived' => true], json_decode((string)$response->getBody(), true));
        self::assertStringNotContainsString('test-secret-value', (string)$response->getBody());
    }

    /**
     * @test
     */
    public function testReportsMissingHeader(): void
    {
        $response = $this->echo();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['authorizationHeaderReceived' => false], json_decode((string)$response->getBody(), true));
    }

    /**
     * @test
     */
    public function testDisabledReturns404(): void
    {
        $this->useSettings(['enabled' => false] + $this->originalSettings);

        self::assertSame(404, $this->echo(['Authorization' => 'Bearer test'])->getStatusCode());
    }
}
