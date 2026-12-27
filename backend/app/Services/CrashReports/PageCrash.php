<?php

namespace App\Services\CrashReports;

/**
 * A crashed page of the interface, as the browser or the interface's server part describes it.
 *
 * Everything here comes from outside: any signed-in user's browser can send it. So nothing is passed on as
 * it is. Only pages and files the interface on this server really has are named, only functions with names
 * a program would have, and the message goes through the same nets as every other text.
 */
class PageCrash
{
    /** What browsers and Node call their own errors. Their messages quote names from the code. */
    private const ENGINE = ['TypeError', 'ReferenceError', 'RangeError', 'SyntaxError', 'URIError', 'EvalError', 'AggregateError', 'InternalError'];

    private const FRAMES = 20;

    private const LINES = 60;

    public function __construct(private AnonymousText $text, private HarmlessWords $harmless, private InterfaceFiles $interface) {}

    /**
     * @param  array{name: string, message?: ?string, stack?: ?string, page?: ?string, side?: ?string}  $crash
     * @return array{type: string, message: string, page: string, side: string, frames: list<array{filename: string, lineno: int, colno: int, function: string, in_app: bool}>}
     */
    public function describe(array $crash): array
    {
        $type = in_array($crash['name'], self::ENGINE, true) || (str_ends_with($crash['name'], 'Error') && $this->harmless->knows($crash['name'])) ? $crash['name'] : 'Error';
        $message = strtok((string) ($crash['message'] ?? ''), "\n") ?: '';
        $frames = $this->frames((string) ($crash['stack'] ?? ''));
        // The files of the last two calls: a name the engine quotes stands in one of them.
        $files = array_values(array_unique(array_column(array_slice($frames, -2), 'filename')));

        return [
            'type' => $type,
            'message' => $this->text->clean($message, 300, in_array($type, self::ENGINE, true) ? $this->namesInCode($message, $this->interface->source($files)) : ''),
            'page' => $this->interface->page((string) ($crash['page'] ?? '')) ?? '[page]',
            'side' => ($crash['side'] ?? '') === 'server' ? 'server' : 'browser',
            'frames' => $frames,
        ];
    }

    /**
     * The names an engine quotes from the code: `Cannot read properties of undefined (reading 'name')`. Only
     * those that do stand there: anybody signed in can send us this, and a domain can be used as a key.
     */
    private function namesInCode(string $message, string $source): string
    {
        preg_match_all("/\((?:reading|setting) '([A-Za-z_\$][\w\$]{0,40})'\)|\(evaluating '([\w\$.\[\]()]{1,80})'\)|\A([A-Za-z_\$][\w\$.]{0,80}) is not (?:a function|defined|iterable|a constructor)|'([A-Za-z_\$][\w\$]{0,40})' before initialization/", mb_substr($message, 0, 500), $m);

        return implode(' ', array_filter(array_merge(...array_slice($m, 1)), fn (string $name): bool => $name !== ''
            && preg_match('/\.(?:[a-z]{2}|com|net|org|info|biz|app|dev|shop|site|store|online|blog|cloud)\z/i', $name) !== 1 && $this->standsIn($source, $name)));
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

        foreach (array_slice(preg_split('/\R/', $stack) ?: [], 0, self::LINES) as $line) {
            // The place first, it is always at the end of the line.
            if (strlen($line) > 1000 || preg_match('#(/_next/static/[\w./~-]{1,160}\.js|\.next/server/[\w./()\[\]~-]{1,200}\.js):(\d{1,7}):(\d{1,9})\)?\s*\z#', $line, $at) !== 1) {
                continue;
            }

            $file = ltrim($at[1], '/');

            if (! $this->interface->has($file)) {
                continue;
            }

            // Chrome and Node: "at name (file:1:2)"; Firefox and Safari: "name@file:1:2".
            preg_match('/\A\s*at\s+([^()]{1,120}?)\s+\(|\A([^@\s]{1,120})@/', $line, $name);
            $frames[] = ['filename' => $file, 'lineno' => (int) $at[2], 'colno' => (int) $at[3], 'function' => $this->functionName(($name[1] ?? '') !== '' ? $name[1] : ($name[2] ?? '')), 'in_app' => true];

            if (count($frames) === self::FRAMES) {
                break;
            }
        }

        return array_reverse($frames);
    }

    /** `t`, `DashboardPage`, `async Object.load [as render]`; what no program would be called becomes a question mark. */
    private function functionName(string $name): string
    {
        if (preg_match('/\A(?:(?:async|new|get|set) ){0,2}[\w$.<>\/]{1,80}(?: \[as [\w$]{1,40}\])?\z/', $name) !== 1) {
            return '?';
        }

        foreach (preg_split('/[^\w]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            // Up to three letters are what a build makes of a name.
            if (strlen($part) > 3 && ! $this->harmless->knows($part)) {
                return '?';
            }
        }

        return $name;
    }

    private function standsIn(string $source, string $name): bool
    {
        foreach (preg_split('/[^\w$]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (preg_match('/(?<![\w$])'.preg_quote($part, '/').'(?![\w$])/', $source) !== 1) {
                return false;
            }
        }

        return true;
    }
}
