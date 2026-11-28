<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Controller;

use Neos\Flow\Mvc\Controller\ActionController;

/**
 * Diagnostics for `./flow mcp:checkEditorAccess`: tells whether the web server passes the Authorization header on to PHP
 * (Plesk and nginx often strip it). Public (`UpAssist.Neos.Mcp:EditorAccessPublic`), but it only exists while Editor
 * access is enabled (EditorAccessAvailabilityMiddleware answers 404 otherwise). It never returns the header itself.
 *
 * It looks at the PSR-7 request exactly as Flow built it, which is what the MCP endpoint's token provider sees too: a
 * header that only exists as a server variable (REDIRECT_HTTP_AUTHORIZATION) does not reach the provider, so it is
 * not reported as received.
 */
class DiagnosticsController extends ActionController
{
    /**
     * Flow answers 406 when the Accept header names none of these (the checker and curl may also send text/html or *\/*).
     *
     * @var list<string>
     */
    protected $supportedMediaTypes = ['application/json', 'text/html'];

    /**
     * GET /neos/mcp/diagnostics/echo-auth
     */
    public function echoAuthAction(): string
    {
        $this->response->setContentType('application/json');
        $this->response->setHttpHeader('Cache-Control', 'no-store');
        return json_encode([
            'authorizationHeaderReceived' => trim($this->request->getHttpRequest()->getHeaderLine('Authorization')) !== '',
        ], JSON_THROW_ON_ERROR);
    }
}
