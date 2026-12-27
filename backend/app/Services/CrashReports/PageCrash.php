<?php

namespace App\Services\CrashReports;

/**
 * A crashed page of the interface, as the browser or the interface's server part describes it.
 *
 * Everything here comes from outside: any signed-in user's browser can send it. So nothing is passed on as
 * it is: the stack is taken apart and only the places in our own files are kept, the page is reduced to its
 * pattern, and the message goes through the same nets as every other text.
 */
class PageCrash
{
    /** What browsers and Node call their own errors. Their messages quote names from the code. */
    private const ENGINE = ['TypeError', 'ReferenceError', 'RangeError', 'SyntaxError', 'URIError', 'EvalError', 'AggregateError', 'InternalError'];

    private const FRAMES = 20;

    public function __construct(private AnonymousText $text) {}

    /**
     * @param  array{name: string, message?: ?string, stack?: ?string, page?: ?string, side?: ?string}  $crash
     * @return array{type: string, message: string, page: string, side: string, frames: list<array{filename: string, lineno: int, colno: int, function: string, in_app: bool}>}
     */
    public function describe(array $crash): array
    {
        $type = preg_match('/\A[A-Za-z]\w{0,60}\z/', $crash['name']) === 1 ? $crash['name'] : 'Error';
        $message = strtok((string) ($crash['message'] ?? ''), "\n") ?: '';

        return [
            'type' => $type,
            'message' => $this->text->clean($message, 300, in_array($type, self::ENGINE, true) ? self::namesInCode($message) : ''),
            'page' => $this->page((string) ($crash['page'] ?? '')),
            'side' => ($crash['side'] ?? '') === 'server' ? 'server' : 'browser',
            'frames' => $this->frames((string) ($crash['stack'] ?? '')),
        ];
    }

    /**
     * The names an engine quotes from the code: `Cannot read properties of undefined (reading 'name')`.
     * A name with a dot is none of them there, it would be a domain used as a key.
     */
    private static function namesInCode(string $message): string
    {
        preg_match_all("/\((?:reading|setting) '([A-Za-z_\$][\w\$]*)'\)|\(evaluating '([\w\$.\[\]()]{1,80})'\)|\A([A-Za-z_\$][\w\$.]{0,80}) is not (?:a function|defined|iterable|a constructor)|'([A-Za-z_\$][\w\$]*)' before initialization/", $message, $m);

        return implode(' ', array_filter(array_merge(...array_slice($m, 1))));
    }

    /** `/applications/12/php` → `/applications/[id]/php`; a segment that is no word of ours goes. */
    private function page(string $page): string
    {
        $segments = array_filter(explode('/', (string) preg_replace('/[?#].*\z/s', '', $page)), fn (string $segment): bool => $segment !== '');

        return '/'.implode('/', array_map(fn (string $segment): string => match (true) {
            // Already a pattern, from the interface's own routes; groups like (app) say nothing.
            preg_match('/\A\[{1,2}(?:\.{3})?[a-z][\w-]{0,40}\]{1,2}\z/i', $segment) === 1 => $segment,
            preg_match('/\A\([a-z-]{1,30}\)\z/', $segment) === 1 => $segment,
            preg_match('/\A[a-z][a-z-]{1,30}\z/', $segment) === 1 && $this->text->clean($segment, 40) === $segment => $segment,
            default => '[id]',
        }, array_slice(array_values($segments), 0, 8)));
    }

    /**
     * Only lines that point into the interface's own files, from `_next` or `.next` on: the address in
     * front of them is the panel's domain.
     *
     * @return list<array{filename: string, lineno: int, colno: int, function: string, in_app: bool}>
     */
    private function frames(string $stack): array
    {
        $frames = [];

        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            // Chrome and Node: "at name (file:1:2)"; Firefox and Safari: "name@file:1:2".
            if (preg_match('#(?:\A\s*at\s+(?:async\s+)?(?<chrome>[\w$.<>\[\] ]{1,80}?)\s+\(|\A(?<firefox>[\w$.<>/]{0,80})@)?[^\s()]*?(?<file>/_next/static/[\w./~-]{1,160}\.js|\.next/server/[\w./()\[\]~-]{1,200}\.js):(?<line>\d{1,7}):(?<column>\d{1,9})#', $line, $m) !== 1) {
                continue;
            }

            $function = trim(($m['chrome'] ?? '') !== '' ? $m['chrome'] : ($m['firefox'] ?? ''));
            $frames[] = ['filename' => ltrim($m['file'], '/'), 'lineno' => (int) $m['line'], 'colno' => (int) $m['column'], 'function' => $function === '' ? '?' : $function, 'in_app' => true];

            if (count($frames) === self::FRAMES) {
                break;
            }
        }

        return array_reverse($frames);
    }
}
