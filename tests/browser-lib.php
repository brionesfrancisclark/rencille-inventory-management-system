<?php
declare(strict_types=1);

/*
 * Browser checks shared by the browser suites (K, Phase 3; B, Phase 4): a minimal Chrome DevTools Protocol
 * client, the list of Chrome processes started with a given profile folder, and the in-page checks
 * (sideways scroll, contrast, labels, names, one h1). Moved unchanged from tests/browser-test.php.
 */

/** A minimal Chrome DevTools Protocol client over a WebSocket (RFC 6455; client frames are masked). */
final class Cdp
{
    /** @var resource */
    private $sock;
    private int $id = 0;
    /** @var list<array> events received while waiting for answers */
    public array $events = [];

    public function __construct(int $port, string $path)
    {
        $s = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $err, 10);
        if ($s === false) {
            throw new RuntimeException("cannot connect to Chrome: $err");
        }
        $this->sock = $s;
        $key = base64_encode(random_bytes(16));
        $this->writeAll("GET $path HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $head = '';
        while (!str_ends_with($head, "\r\n\r\n")) {
            $head .= $this->readExact(1, microtime(true) + 10);
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('#^HTTP/1\.1 101#', $head) || stripos($head, "Sec-WebSocket-Accept: $accept") === false) {
            throw new RuntimeException("WebSocket handshake refused: $head");
        }
    }

    public function send(string $method, array $params = [], ?string $session = null, float $timeout = 60): array
    {
        $id = ++$this->id;
        $msg = ['id' => $id, 'method' => $method, 'params' => (object) $params];
        if ($session !== null) {
            $msg['sessionId'] = $session;
        }
        $this->frame(json_encode($msg, JSON_UNESCAPED_SLASHES));
        $deadline = microtime(true) + $timeout;
        while (true) {
            $m = $this->message($deadline);
            if (($m['id'] ?? null) === $id) {
                if (isset($m['error'])) {
                    throw new RuntimeException("$method: " . json_encode($m['error']));
                }
                return $m['result'] ?? [];
            }
            if (isset($m['method'])) {
                $this->events[] = $m;
            }
        }
    }

    /** Waits for an event (already received or still to come). */
    public function wait(string $method, float $timeout = 30): array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            foreach ($this->events as $i => $e) {
                if ($e['method'] === $method) {
                    array_splice($this->events, $i, 1);
                    return $e;
                }
            }
            $m = $this->message($deadline);
            if (isset($m['method'])) {
                $this->events[] = $m;
            }
        }
    }

    private function frame(string $payload): void
    {
        $len = strlen($payload);
        $head = chr(0x81) . match (true) {
            $len < 126 => chr(0x80 | $len),
            $len < 65536 => chr(0x80 | 126) . pack('n', $len),
            default => chr(0x80 | 127) . pack('J', $len),
        };
        $mask = random_bytes(4);
        $this->writeAll($head . $mask . ($payload ^ substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len)));
    }

    private function message(float $deadline): array
    {
        $data = '';
        while (true) {
            [$b0, $b1] = array_values(unpack('C2', $this->readExact(2, $deadline)));
            $len = $b1 & 0x7F;
            if ($len === 126) {
                $len = unpack('n', $this->readExact(2, $deadline))[1];
            } elseif ($len === 127) {
                $len = unpack('J', $this->readExact(8, $deadline))[1];
            }
            $mask = ($b1 & 0x80) ? $this->readExact(4, $deadline) : '';
            $part = $len > 0 ? $this->readExact($len, $deadline) : '';
            if ($mask !== '') {
                $part ^= substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len);
            }
            $op = $b0 & 0x0F;
            if ($op === 0x8) {
                throw new RuntimeException('Chrome closed the connection');
            }
            if ($op === 0x9) {   // ping -> pong
                $this->writeAll(chr(0x8A) . chr(0x80 | strlen($part)) . "\0\0\0\0" . $part);
                continue;
            }
            $data .= $part;
            if ($b0 & 0x80) {
                return json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            }
        }
    }

    private function readExact(int $n, float $deadline): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new RuntimeException('timed out waiting for Chrome');
            }
            $r = [$this->sock];
            $w = $e = null;
            if (stream_select($r, $w, $e, (int) $left, (int) (fmod($left, 1) * 1e6)) === 0) {
                continue;
            }
            $chunk = fread($this->sock, min(1 << 20, $n - strlen($buf)));
            if ($chunk === false || ($chunk === '' && feof($this->sock))) {
                throw new RuntimeException('connection to Chrome lost');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function writeAll(string $s): void
    {
        while ($s !== '') {
            $n = fwrite($this->sock, $s);
            if ($n === false || $n === 0) {
                throw new RuntimeException('cannot write to Chrome');
            }
            $s = substr($s, $n);
        }
    }
}

/** Process ids of Chrome processes using $profile (only ever the ones this test started). */
function chrome_processes(string $profile): array
{
    $needle = str_replace("'", "''", basename(dirname($profile)));
    $ps = "Get-CimInstance Win32_Process | Where-Object { \$_.CommandLine -like '*$needle*' -and \$_.Name -match '^(chrome|msedge)\\.exe\$' } | ForEach-Object { \$_.ProcessId }";
    [, $out] = run_cmd(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $ps]);
    return array_values(array_filter(array_map('intval', preg_split('/\s+/', trim($out)))));
}

/** The in-page checks (no page script is changed; CDP runs this outside the page's CSP). Returns JSON. */
function browser_check_js(): string
{
    return <<<'JS'
(() => {
  const out = {overflow: null, contrast: [], disabledMin: null, checked: 0, unknown: [], labels: [], unnamed: [], noAlt: 0, h1: 0};
  const de = document.documentElement;
  const desc = el => el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') +
      (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : '');
  const vw = de.clientWidth;
  if (de.scrollWidth > vw + 1) {
    const wide = [];
    for (const el of document.body.querySelectorAll('*')) {
      const r = el.getBoundingClientRect();
      if (r.width > 0 && r.right > vw + 1) { wide.push(desc(el) + ' right=' + Math.round(r.right)); if (wide.length >= 6) break; }
    }
    out.overflow = {scrollWidth: de.scrollWidth, clientWidth: vw, elements: wide};
  }
  const parse = s => {
    const m = /^rgba?\(([^)]+)\)$/.exec(String(s).trim());
    if (!m) return null;
    const p = m[1].split(/[\s,\/]+/).filter(x => x !== '').map(parseFloat);
    return p.length >= 3 ? [p[0], p[1], p[2], p.length > 3 ? p[3] : 1] : null;
  };
  const over = (t, b) => [t[0] * t[3] + b[0] * (1 - t[3]), t[1] * t[3] + b[1] * (1 - t[3]), t[2] * t[3] + b[2] * (1 - t[3]), 1];
  const lin = v => { v /= 255; return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
  const lum = c => 0.2126 * lin(c[0]) + 0.7152 * lin(c[1]) + 0.0722 * lin(c[2]);
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  // Every possible background under el: solid colours blended, gradients as each of their colour stops.
  const backgrounds = el => {
    const layers = [];
    for (let e = el; e; e = e.parentElement) {
      const cs = getComputedStyle(e);
      if (cs.backgroundImage && cs.backgroundImage.includes('gradient')) {
        const stops = (cs.backgroundImage.match(/rgba?\([^)]+\)/g) || []).map(parse).filter(Boolean);
        if (!stops.length) return null;
        layers.push(stops);
      }
      const c = parse(cs.backgroundColor);
      if (c && c[3] > 0) { layers.push(c); if (c[3] >= 1) break; }
    }
    let cands = [[255, 255, 255, 1]];
    for (let i = layers.length - 1; i >= 0; i--) {
      const l = layers[i];
      if (Array.isArray(l[0])) { const n = []; for (const c of cands) for (const s of l) n.push(over(s, c)); cands = n.slice(0, 64); }
      else cands = cands.map(c => over(l, c));
    }
    return cands;
  };
  const opacity = el => { let o = 1; for (let e = el; e; e = e.parentElement) o *= parseFloat(getComputedStyle(e).opacity); return o; };
  const visible = el => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width >= 2 && r.height >= 2 && cs.visibility === 'visible'; };
  const inactive = el => !!el.closest('[aria-disabled="true"], .disabled, :disabled, fieldset[disabled]');
  const judge = (el, colour, text) => {
    const cs = getComputedStyle(el);
    const fg0 = parse(colour), bgs = backgrounds(el), op = opacity(el);
    if (op < 0.05) return;
    if (!fg0 || !bgs) { out.unknown.push(desc(el) + ' ' + colour); return; }
    const size = parseFloat(cs.fontSize), bold = parseInt(cs.fontWeight, 10) >= 700;
    const need = (size >= 24 || (size >= 18.66 && bold)) ? 3 : 4.5;
    let worst = 99, wbg = null;
    for (const bg of bgs) { const rt = ratio(over([fg0[0], fg0[1], fg0[2], fg0[3] * op], bg), bg); if (rt < worst) { worst = rt; wbg = bg; } }
    out.checked++;
    if (inactive(el)) { out.disabledMin = Math.min(out.disabledMin === null ? 99 : out.disabledMin, Math.round(worst * 100) / 100); return; }
    if (worst < need) out.contrast.push({el: desc(el), text: text.slice(0, 40), ratio: Math.round(worst * 100) / 100, need,
                                        fg: colour, bg: 'rgb(' + wbg.slice(0, 3).map(Math.round).join(',') + ')'});
  };
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT,
      {acceptNode: n => n.nodeValue.trim() ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT});
  const done = new Set();
  for (let n = walker.nextNode(); n; n = walker.nextNode()) {
    const el = n.parentElement;
    if (!el || done.has(el) || el.closest('script, style, noscript, template, select')) continue;
    done.add(el);
    if (visible(el)) judge(el, getComputedStyle(el).color, n.nodeValue.trim());
  }
  for (const el of document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), select, textarea')) {
    if (!visible(el)) continue;
    if (el.value) judge(el, getComputedStyle(el).color, el.type === 'password' ? '(password)' : String(el.value));
    else if (el.placeholder) judge(el, getComputedStyle(el, '::placeholder').color, 'placeholder: ' + el.placeholder);
  }
  for (const el of document.querySelectorAll('input:not([type=hidden]), select, textarea')) {
    if (!(el.labels && el.labels.length) && !el.getAttribute('aria-label') && !el.getAttribute('aria-labelledby')) out.labels.push(desc(el));
  }
  for (const el of document.querySelectorAll('a[href], button')) {
    const name = (el.textContent || '').trim() || el.getAttribute('aria-label') || el.getAttribute('title') || '';
    if (!name) out.unnamed.push(desc(el));
  }
  out.noAlt = document.querySelectorAll('img:not([alt])').length;
  out.h1 = document.querySelectorAll('h1').length;
  out.lang = de.lang;
  out.theme = de.getAttribute('data-bs-theme');
  out.path = location.pathname + location.search;
  return JSON.stringify(out);
})()
JS;
}

/**
 * One headless Chrome with its own profile in a test run's temporary folder, one tab, and the checks of every
 * page view (the same steps as tests/browser-test.php, as methods). Only the processes started with that
 * profile folder are ever stopped.
 */
final class BrowserSession
{
    public const WIDTHS = [360 => 740, 768 => 1024, 1280 => 800, 1920 => 1080];   // width => window height
    public const THEMES = ['dark', 'light'];

    public ?Cdp $cdp = null;
    public string $S = '';
    /** @var list<array> name, width, theme, ok, texts checked, lowest inactive ratio, file */
    public array $summary = [];
    private $proc = null;
    private string $profile;
    private int $pid = 0;
    private string $check;

    public function __construct(private readonly string $base, private readonly string $tdir, private readonly string $shots)
    {
        $this->check = browser_check_js();
        $this->profile = "$tdir/browser-profile";
    }

    /** Starts Chrome (or only the browser named, e.g. msedge.exe). Call close() afterwards in any case (finally), also when this fails. */
    public function start(?string $only = null): void
    {
        $tdir = $this->tdir;
        $exe = null;
        foreach (['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
                  'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe'] as $e) {
            if (is_file($e) && ($only === null || basename($e) === $only)) {
                $exe = $e;
                break;
            }
        }
        if ($exe === null) {
            throw new RuntimeException('Chrome or Edge is not installed (needed for the browser checks)');
        }
        mkdir($this->profile);
        $this->proc = proc_open([$exe, '--headless=new', '--remote-debugging-port=0', "--user-data-dir={$this->profile}", '--no-first-run', '--no-default-browser-check',
                   '--disable-extensions', '--disable-background-networking', '--disable-sync', '--disable-component-update', '--disable-default-apps',
                   '--disable-client-side-phishing-detection', '--disable-features=Translate,OptimizationHints,MediaRouter', '--no-pings',
                   '--hide-scrollbars', '--mute-audio', '--force-color-profile=srgb', 'about:blank'],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', "$tdir/browser.out", 'w'], 2 => ['file', "$tdir/browser.err", 'w']], $pipes);
        $this->pid = is_resource($this->proc) ? (int) proc_get_status($this->proc)['pid'] : 0;
        $portFile = "{$this->profile}/DevToolsActivePort";
        for ($i = 0; $i < 100 && !is_file($portFile); $i++) {
            usleep(200000);
        }
        $lines = is_file($portFile) ? file($portFile, FILE_IGNORE_NEW_LINES) : [];
        echo 'browser: ' . basename($exe) . " (pid {$this->pid}), own profile in the run's temporary folder\n";
        if (count($lines) < 2) {
            throw new RuntimeException('Chrome did not start (no DevToolsActivePort)');
        }
        $this->cdp = new Cdp((int) $lines[0], $lines[1]);
        $target = $this->cdp->send('Target.createTarget', ['url' => 'about:blank'])['targetId'];
        $this->S = $this->cdp->send('Target.attachToTarget', ['targetId' => $target, 'flatten' => true])['sessionId'];
        foreach (['Page.enable', 'Runtime.enable', 'Log.enable'] as $m) {
            $this->cdp->send($m, [], $this->S);
        }
        $this->cdp->send('Page.addScriptToEvaluateOnNewDocument', ['source' =>
            "document.addEventListener('securitypolicyviolation', e => console.error('CSP violation: ' + e.violatedDirective + ' ' + e.blockedURI));"], $this->S);
    }

    public function js(string $expr, bool $await = false): mixed
    {
        $r = $this->cdp->send('Runtime.evaluate', ['expression' => $expr, 'returnByValue' => true, 'awaitPromise' => $await], $this->S);
        if (isset($r['exceptionDetails'])) {
            throw new RuntimeException('page script failed: ' . json_encode($r['exceptionDetails']));
        }
        return $r['result']['value'] ?? null;
    }

    /** Waits for fonts, two frames and any running CSS transition (colours are measured after them). */
    public function settle(): void
    {
        $this->js('document.fonts.ready.then(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))))', true);
        $this->js("new Promise(r => { const t0 = performance.now(); (function w() { const busy = document.getAnimations().some(a => a.playState === 'running' && a.effect && a.effect.getTiming().iterations !== Infinity); if (!busy || performance.now() - t0 > 3000) r(); else requestAnimationFrame(w); })(); })", true);
    }

    /** Runs $action and waits for the next page load. */
    public function load(callable $action): void
    {
        $this->cdp->events = array_values(array_filter($this->cdp->events, static fn($e) => $e['method'] !== 'Page.loadEventFired'));
        $action();
        $this->cdp->wait('Page.loadEventFired', 30);
        $this->settle();
    }

    public function go(string $path): void
    {
        $this->load(fn() => $this->cdp->send('Page.navigate', ['url' => $this->base . $path], $this->S));
    }

    /** Clicks the element matched by $selector and waits for the page it opens. */
    public function submit(string $selector): void
    {
        $this->load(fn() => $this->js('document.querySelector(' . json_encode($selector) . ').click()'));
    }

    public function viewport(int $w, int $h): void
    {
        $this->cdp->send('Emulation.setDeviceMetricsOverride', ['width' => $w, 'height' => $h, 'deviceScaleFactor' => 1, 'mobile' => $w < 992], $this->S);
    }

    /** Presses and releases a key on the keyboard (Phase 10). */
    public function key(string $key): void
    {
        $code = ['Tab' => 9, 'Enter' => 13, 'Escape' => 27][$key];
        $k = ['key' => $key, 'code' => $key, 'windowsVirtualKeyCode' => $code, 'nativeVirtualKeyCode' => $code];
        $this->cdp->send('Input.dispatchKeyEvent', ['type' => $key === 'Enter' ? 'keyDown' : 'rawKeyDown'] + ($key === 'Enter' ? ['text' => "\r"] : []) + $k, $this->S);
        $this->cdp->send('Input.dispatchKeyEvent', ['type' => 'keyUp'] + $k, $this->S);
    }

    /** Types a text with the keyboard into whatever has the focus (Phase 10). */
    public function type(string $text): void
    {
        foreach (mb_str_split($text) as $c) {
            $code = mb_ord(mb_strtoupper($c));
            $this->cdp->send('Input.dispatchKeyEvent', ['type' => 'keyDown', 'key' => $c, 'text' => $c, 'windowsVirtualKeyCode' => $code], $this->S);
            $this->cdp->send('Input.dispatchKeyEvent', ['type' => 'keyUp', 'key' => $c, 'windowsVirtualKeyCode' => $code], $this->S);
        }
    }

    /** The page's own theme switch (app.js), like a click; then the page is reloaded as served. */
    public function theme(string $want): void
    {
        if ($this->js('document.documentElement.dataset.bsTheme') === $want) {
            return;
        }
        $this->js("document.querySelector('form[data-theme-form] button[type=submit]').click()");
        for ($i = 0; $i < 50 && $this->js('document.documentElement.dataset.bsTheme') !== $want; $i++) {
            usleep(100000);
        }
        $this->load(fn() => $this->cdp->send('Page.reload', [], $this->S));
    }

    /** Problems the browser reported since the last call (console errors, script errors, failed loads, CSP). */
    public function problems(string $docUrl = ''): array
    {
        $p = [];
        foreach ($this->cdp->events as $e) {
            $m = $e['method'];
            $a = $e['params'] ?? [];
            if ($m === 'Runtime.exceptionThrown') {
                $p[] = 'script error: ' . ($a['exceptionDetails']['exception']['description'] ?? $a['exceptionDetails']['text'] ?? '?');
            } elseif ($m === 'Runtime.consoleAPICalled' && in_array($a['type'] ?? '', ['error', 'assert'], true)) {
                $p[] = 'console: ' . implode(' ', array_map(static fn($x) => (string) ($x['value'] ?? $x['description'] ?? ''), $a['args'] ?? []));
            } elseif ($m === 'Log.entryAdded' && ($a['entry']['level'] ?? '') === 'error'
                      // the page itself answering 404/422 on purpose (the page suite checks those codes); its files must still load
                      && !(($a['entry']['source'] ?? '') === 'network' && ($a['entry']['url'] ?? '') === $docUrl)) {
                $p[] = 'log: ' . ($a['entry']['text'] ?? '') . ' ' . ($a['entry']['url'] ?? '');
            }
        }
        $this->cdp->events = [];
        return $p;
    }

    public function shot(string $file, bool $fullPage, int $w, int $h): void
    {
        if ($fullPage) {
            $m = $this->cdp->send('Page.getLayoutMetrics', [], $this->S);
            $ch = (int) ceil($m['cssContentSize']['height'] ?? $h);
            if ($ch > $h) {
                $this->viewport($w, min($ch, 12000));
                $this->settle();
            }
        }
        $png = $this->cdp->send('Page.captureScreenshot', ['format' => 'png'], $this->S)['data'];
        file_put_contents($file, base64_decode($png));
        if ($fullPage) {
            $this->viewport($w, $h);
            $this->settle();
        }
    }

    /** Checks the current page and saves a screenshot <name>-<width>-<theme>.png. */
    public function inspect(string $name, int $w, string $th, bool $fullPage = true): bool
    {
        $h = self::WIDTHS[$w];
        $r = json_decode((string) $this->js($this->check), true);
        $p = $this->problems((string) $this->js('location.href'));
        $file = sprintf('%s/%s-%04d-%s.png', $this->shots, $name, $w, $th);
        $this->shot($file, $fullPage, $w, $h);
        $label = sprintf('%-26s %4d px %-5s', $name, $w, $th);
        $ok = T::check($r['theme'] === $th && $r['overflow'] === null && $p === [] && $r['contrast'] === [] && $r['labels'] === [] && $r['unnamed'] === []
                && $r['noAlt'] === 0 && $r['h1'] === 1 && $r['lang'] === 'en' && $r['unknown'] === [],
            "$label  no sideways scroll, no browser errors, contrast AA ({$r['checked']} texts), labels/names, one h1",
            json_encode(array_filter(['theme' => $r['theme'] === $th ? null : $r['theme'], 'overflow' => $r['overflow'], 'browser' => $p, 'contrast' => $r['contrast'],
                'labels' => $r['labels'], 'unnamed' => $r['unnamed'], 'noAlt' => $r['noAlt'] ?: null, 'h1' => $r['h1'] === 1 ? null : $r['h1'], 'unknown' => $r['unknown']]),
                JSON_UNESCAPED_SLASHES));
        $this->summary[] = [$name, $w, $th, $ok, $r['checked'], $r['disabledMin'], basename($file)];
        return $ok;
    }

    /**
     * Every width (or the ones given) and both themes of a page; $prepare runs after loading. The screenshot
     * shows the whole page, or only the window when $prepare is given (unless $fullPage says otherwise).
     */
    public function everyView(string $name, string $path, ?callable $prepare = null, array $widths = [], ?bool $fullPage = null): void
    {
        foreach (self::THEMES as $th) {
            foreach ($widths ?: array_keys(self::WIDTHS) as $w) {
                $this->viewport($w, self::WIDTHS[$w]);
                $this->go($path);
                $this->theme($th);
                if ($prepare !== null) {
                    $prepare($w, $th);
                }
                $this->inspect($name, $w, $th, $fullPage ?? $prepare === null);
            }
        }
    }

    /** Closes Chrome (Browser.close) and checks that no process with this profile is left. */
    public function close(): void
    {
        try {
            $this->cdp?->send('Browser.close', [], null, 5);
        } catch (Throwable) {
            // the connection closes as Chrome exits
        }
        for ($i = 0; $i < 75 && is_resource($this->proc) && proc_get_status($this->proc)['running']; $i++) {
            usleep(200000);
        }
        for ($i = 0; $i < 25 && chrome_processes($this->profile) !== []; $i++) {
            usleep(200000);
        }
        $left = chrome_processes($this->profile);
        foreach ($left as $pid) {   // only processes started with this run's own profile folder
            run_cmd(['taskkill', '/PID', (string) $pid, '/T', '/F']);
        }
        T::check($left === [], 'Chrome closed by itself, with all its helper processes', $left === [] ? '' : 'had to stop: ' . implode(', ', $left));
        if (is_resource($this->proc)) {
            proc_close($this->proc);
        }
    }
}
