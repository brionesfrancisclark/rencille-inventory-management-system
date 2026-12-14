<?php
declare(strict_types=1);

/*
 * HTTP client for the page tests (suites W and V): one Client = one browser with its own cookies, no automatic
 * redirects. Pages that print a PHP warning or error are collected in the global $PHP_ERRORS_IN_PAGES.
 * Moved unchanged from tests/web-test.php (Phase 3) so the Phase 4 page tests use the same client.
 */

$GLOBALS['PHP_ERRORS_IN_PAGES'] ??= [];

final class Resp
{
    public function __construct(public int $status, public array $headers, public string $body, public array $cookies)
    {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function location(): string
    {
        return (string) $this->header('location');
    }

    /** The CSRF token of the first form on the page. */
    public function token(): string
    {
        return preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $this->body, $m) ? $m[1] : '';
    }

    public function has(string $text): bool
    {
        return str_contains($this->body, $text);
    }

    public function theme(): string
    {
        return preg_match('/<html[^>]* data-bs-theme="([a-z]+)"/', $this->body, $m) ? $m[1] : '';
    }

    /** The raw Set-Cookie line for $name, or null. */
    public function setCookie(string $name): ?string
    {
        foreach ($this->cookies as $c) {
            if (str_starts_with($c, "$name=")) {
                return $c;
            }
        }
        return null;
    }
}

/** One browser: its own cookies (session), no automatic redirects. */
final class Client
{
    private \CurlHandle $h;

    public function __construct(private readonly string $base)
    {
        $this->h = curl_init();
        curl_setopt_array($this->h, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60]);
    }

    public function get(string $path, array $headers = []): Resp
    {
        curl_setopt($this->h, CURLOPT_HTTPGET, true);
        return $this->send($path, $headers);
    }

    public function post(string $path, array $fields, array $headers = []): Resp
    {
        curl_setopt($this->h, CURLOPT_POST, true);
        curl_setopt($this->h, CURLOPT_POSTFIELDS, http_build_query($fields));
        return $this->send($path, $headers);
    }

    /** POST with files (multipart/form-data), Phase 9. */
    public function postRaw(string $path, array $fields): Resp
    {
        curl_setopt($this->h, CURLOPT_POST, true);
        curl_setopt($this->h, CURLOPT_POSTFIELDS, $fields);
        return $this->send($path, ['Expect:']);
    }

    /** GET, following redirects inside this system (at most 5). */
    public function open(string $path): Resp
    {
        $r = $this->get($path);
        for ($i = 0; $i < 5 && in_array($r->status, [302, 303], true); $i++) {
            $r = $this->get(substr($r->location(), strlen((string) parse_url($this->base, PHP_URL_PATH))));
        }
        return $r;
    }

    public function cookie(string $name): ?string
    {
        foreach (curl_getinfo($this->h, CURLINFO_COOKIELIST) as $line) {
            $f = explode("\t", $line);
            if (($f[5] ?? '') === $name) {
                return $f[6] ?? '';
            }
        }
        return null;
    }

    public function setCookie(string $name, string $value): void
    {
        $host = (string) parse_url($this->base, PHP_URL_HOST);
        $path = parse_url($this->base, PHP_URL_PATH) . '/';
        curl_setopt($this->h, CURLOPT_COOKIELIST, "#HttpOnly_$host\tFALSE\t$path\tFALSE\t0\t$name\t$value");
    }

    private function send(string $path, array $headers): Resp
    {
        global $PHP_ERRORS_IN_PAGES;
        $hdrs = [];
        $cookies = [];
        curl_setopt($this->h, CURLOPT_URL, $this->base . $path);
        curl_setopt($this->h, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($this->h, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$hdrs, &$cookies): int {
            if (preg_match('/^HTTP\//', $line)) {
                $hdrs = [];
                $cookies = [];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $hdrs[strtolower(trim($k))][] = trim($v);
                if (strtolower(trim($k)) === 'set-cookie') {
                    $cookies[] = trim($v);
                }
            }
            return strlen($line);
        });
        $body = curl_exec($this->h);
        if ($body === false) {
            throw new RuntimeException("request $path failed: " . curl_error($this->h));
        }
        if (preg_match('/<b>(Warning|Notice|Deprecated|Fatal error|Parse error)<\/b>|(Warning|Notice|Deprecated|Fatal error): /', $body)) {
            $PHP_ERRORS_IN_PAGES[] = $path;
        }
        return new Resp((int) curl_getinfo($this->h, CURLINFO_RESPONSE_CODE), $hdrs, $body, $cookies);
    }
}

/**
 * The POST forms of a page as a browser would send them unchanged: [[address inside the system, fields, has a file field]].
 * $path is the system's folder in the address (/rencille). The Preview and Change buttons are not pressed (Phase 10).
 */
function post_forms(Resp $r, string $path): array
{
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="UTF-8">' . $r->body);
    $res = [];
    foreach ($d->getElementsByTagName('form') as $form) {
        if (strtolower($form->getAttribute('method')) !== 'post') {
            continue;
        }
        $fields = [];
        foreach ((new DOMXPath($d))->query('.//input|.//textarea|.//select|.//button', $form) as $el) {
            $n = $el->getAttribute('name');
            $type = strtolower($el->getAttribute('type'));
            if ($n === '' || $n === 'preview' || $n === 'edit' || $type === 'checkbox' && !$el->hasAttribute('checked')
                || $type === 'radio' && isset($fields[$n]) && !$el->hasAttribute('checked')) {
                continue;
            }
            $value = $el->getAttribute('value');
            if ($el->nodeName === 'textarea') {
                $value = $el->textContent;
            } elseif ($el->nodeName === 'select') {
                $value = '';
                foreach ((new DOMXPath($d))->query('.//option', $el) as $k => $o) {
                    if ($value === '' || $o->hasAttribute('selected')) {
                        $value = $o->getAttribute('value');
                    }
                }
            }
            $fields[$n] = $value;
        }
        $res[] = [substr(html_entity_decode($form->getAttribute('action')), strlen($path)), $fields, $form->getAttribute('enctype') !== ''];
    }
    return $res;
}
