<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Footfall\Model\Limits;

final class FootfallCollectController extends BaseController
{
    public function collect(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        header_remove('Set-Cookie');

        $body = (string) file_get_contents('php://input', false, null, 0, Limits::BODY_MAX + 1);
        $server = [];
        foreach ([
            'HTTP_USER_AGENT',
            'HTTP_ORIGIN',
            'HTTP_DNT',
            'HTTP_SEC_GPC',
            'HTTP_CF_IPCOUNTRY',
            'HTTP_CLOUDFRONT_VIEWER_COUNTRY',
        ] as $key) {
            $value = $this->request->getServerVariable($key);
            // Request returns an empty string for both missing and empty headers.
            if ($value !== '' || $this->hasServerVariable($key)) {
                $server[$key] = $value;
            }
        }

        $result = $this->footfallCollector->handle(
            $this->request->getMethod(),
            $body,
            $server,
            $this->request->getIpAddress(),
            time()
        );
        foreach ($result['headers'] as $name => $value) {
            $this->response->withHeader($name, $value);
        }

        $this->response->withStatusCode($result['status'])->withBody('');
        header_remove('Set-Cookie');
        $this->response->send();
    }

    protected function hasServerVariable(string $key): bool
    {
        // Kanboard's Request has no presence accessor and uses $_SERVER for live requests.
        return array_key_exists($key, $_SERVER);
    }
}
