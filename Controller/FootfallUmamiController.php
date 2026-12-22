<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Footfall\Model\Limits;
use Kanboard\Plugin\Footfall\Model\Replay;

/** Umami's URLs: /footfall/api/… (or …?controller=FootfallUmamiController&action=api&plugin=Footfall&p=/api/…). */
final class FootfallUmamiController extends BaseController
{
    private const SERVER = [
        'HTTP_USER_AGENT', 'HTTP_ORIGIN', 'HTTP_DNT', 'HTTP_SEC_GPC', 'HTTP_CF_IPCOUNTRY',
        'HTTP_CLOUDFRONT_VIEWER_COUNTRY', 'HTTP_AUTHORIZATION', 'HTTP_X_UMAMI_SHARE_TOKEN', 'HTTP_X_UMAMI_API_KEY',
        'HTTP_APP_KEY', 'REDIRECT_HTTP_AUTHORIZATION',
    ];

    public function api(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        header_remove('Set-Cookie');

        [$path, $extra] = self::splitPath($this->request->getStringParam('p'), $_GET);
        $method = strtoupper($this->request->getMethod());
        $body = $method === 'POST'
            ? (string) file_get_contents('php://input', false, null, 0, (str_starts_with($path, '/api/replay') ? Replay::BODY_MAX : Limits::COMPAT_BODY_MAX) + 1)
            : '';
        $server = [];
        foreach (self::SERVER as $key) {
            if (array_key_exists($key, $_SERVER) || $this->request->getServerVariable($key) !== '') {
                $server[$key] = $this->request->getServerVariable($key);
            }
        }
        $server['HTTP_AUTHORIZATION'] ??= $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        $result = $this->footfallUmami->handle($method, $path, $extra, $body, $server, $this->request->getIpAddress(), time());
        foreach ($result['headers'] as $name => $value) {
            $this->response->withHeader($name, $value);
        }
        $this->response->withStatusCode($result['status'])->withBody($result['body']);
        header_remove('Set-Cookie');
        $this->response->send();
    }

    /**
     * The Umami path and its query. A query appended to the p= fallback arrives inside p itself
     * ("/api/x?startAt=1"), and later parameters arrive as ordinary ones.
     *
     * @return array{string, array}
     */
    public static function splitPath(string $raw, array $get = []): array
    {
        [$path, $inner] = array_pad(explode('?', $raw, 2), 2, '');
        if (!preg_match('~\A/api(?:/[A-Za-z0-9_.-]+)*\z~', $path) || str_contains($path, '..')) {
            return ['', []];
        }
        parse_str($inner, $query);
        unset($get['controller'], $get['action'], $get['plugin'], $get['p']);
        return [$path, array_filter($query + $get, 'is_string')];
    }
}
