<?php

namespace App\Services\CrashReports;

use Error;
use ErrorException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

/**
 * An exception in the words of a crash report: what it is, what it said without anything private, and the
 * way through our code. Never the arguments of a call, and never what a request carried.
 */
class ErrorDescription
{
    private const FRAMES = 30;

    /** Details of our own exceptions that are codes from our source, never a value. */
    private const CODES = ['step', 'reason', 'feature'];

    public function __construct(private AnonymousText $text, private FailedCommands $commands) {}

    /**
     * @return array{type: string, message: string, fingerprint: list<string>, exception: array<string, mixed>, extra: array<string, mixed>}
     */
    public function of(Throwable $e): array
    {
        $values = [];

        // The one that was thrown last comes last.
        for ($one = $e; $one !== null && count($values) < 3; $one = $one->getPrevious()) {
            array_unshift($values, ['type' => $this->type($one), 'value' => $this->message($one), 'stacktrace' => ['frames' => $this->frames($one)]]);

            // Its previous one says the same, and is already in the message.
            if ($one instanceof QueryException) {
                break;
            }
        }

        $last = $values[array_key_last($values)];
        $operation = $this->commands->describe(self::reference($e));

        return [
            'type' => $last['type'],
            'message' => $last['value'],
            'fingerprint' => $this->fingerprint($e),
            'exception' => ['values' => $values],
            'extra' => array_filter([
                'operation' => $operation,
                'sql' => $e instanceof QueryException ? $this->statement($e) : null,
            ], fn ($value): bool => $value !== null),
        ];
    }

    /**
     * What makes two errors the same: the class, the place in our code, and for errors of PHP itself what
     * they say. Without line numbers, which move with every release.
     *
     * @return list<string>
     */
    public function fingerprint(Throwable $e): array
    {
        $place = ['', ''];

        foreach (array_reverse($this->frames($e)) as $frame) {
            $place = $place[0] === '' ? [$frame['filename'], $frame['function']] : $place;

            // The exception's own class only builds it; what counts is who threw it.
            if ($frame['in_app'] && ! str_starts_with($frame['filename'], 'app/Exceptions/')) {
                $place = [$frame['filename'], $frame['function']];

                break;
            }
        }

        $said = $e instanceof Error || $e instanceof ErrorException || $e instanceof QueryException
            ? (preg_replace('/\d+/', 'N', $this->message($e)) ?? '')
            : '';
        $operation = $this->commands->describe(self::reference($e));

        return array_values(array_filter([$this->type($e), ...$place, $said, (string) ($operation['feature'] ?? ''), (string) ($operation['op'] ?? ''), ...array_values($this->codes($e))], fn (string $part): bool => $part !== ''));
    }

    /** The reference our own exceptions carry, the same for a failure that arrives twice. */
    public static function reference(Throwable $e): ?string
    {
        $reference = property_exists($e, 'reference') ? ($e->reference ?? null) : null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /** @return array<string, string> */
    public function codes(Throwable $e): array
    {
        $codes = [];

        foreach (self::CODES as $name) {
            $value = property_exists($e, $name) ? ($e->{$name} ?? null) : null;

            if (is_string($value) && preg_match('/\A[a-z0-9_.:-]{1,60}\z/', $value) === 1) {
                $codes[$name] = $value;
            }
        }

        return $codes;
    }

    private function type(Throwable $e): string
    {
        // `class@anonymous` is followed by the path of its file.
        return Str::before($e::class, "\0");
    }

    private function message(Throwable $e): string
    {
        // Laravel's own message has the statement with all its values in it.
        if ($e instanceof QueryException) {
            return $this->text->clean((string) $e->getPrevious()?->getMessage(), 300, $this->identifiers($e));
        }

        // Ours: often translated, and written for the person who has the names in front of them.
        if (str_starts_with($e::class, 'App\\Exceptions\\')) {
            return implode(', ', array_map(fn (string $name, string $code): string => "{$name} {$code}", array_keys($this->codes($e)), $this->codes($e)));
        }

        // From the second line on it is the answer of somebody else's server.
        if ($e instanceof RequestException) {
            return 'HTTP '.$e->response->status();
        }

        $first = Str::before(trim($e->getMessage()), "\n");

        // Google's client gives the whole answer as the message.
        if (str_starts_with($first, '{') || str_starts_with($first, '[{')) {
            return 'an answer in JSON, code '.(int) $e->getCode();
        }

        return $this->text->clean($first, 500, $this->code($e));
    }

    /** A statement as we wrote it: question marks where the values were, and nothing between quotes. */
    private function statement(QueryException $e): string
    {
        return $this->text->clean($this->withoutValues($e->getSql()), 1000, $this->identifiers($e));
    }

    private function identifiers(QueryException $e): string
    {
        return $this->withoutValues($e->getSql());
    }

    private function withoutValues(string $sql): string
    {
        return preg_replace("/'(?:[^']|'')*'/", '?', $sql) ?? '';
    }

    /** Our source around the error and the calls that led to it: a quoted word that stands there is ours. */
    private function code(Throwable $e): string
    {
        $code = '';
        $places = [[$e->getFile(), $e->getLine()]];

        foreach (array_slice($e->getTrace(), 0, 12) as $call) {
            $places[] = [$call['file'] ?? '', $call['line'] ?? 0];
        }

        foreach ($places as [$file, $line]) {
            $path = AnonymousText::inPanel($file);

            // Eight lines on both sides: a call can be written over several.
            if ($path !== null && str_ends_with($path, '.php')) {
                $code .= implode('', array_slice(@file(base_path($path)) ?: [], max(0, $line - 9), 17));
            }

            if (strlen($code) > 40000) {
                break;
            }
        }

        return $code;
    }

    /**
     * Oldest call first, as the receiving side wants it. PHP names in each step the function that was
     * called and the line that called it; here each line gets the function it stands in.
     *
     * @return list<array{filename: string, lineno: int, function: string, in_app: bool}>
     */
    private function frames(Throwable $e): array
    {
        $frames = [];
        $at = [$e->getFile(), $e->getLine()];

        foreach ($e->getTrace() as $call) {
            $frames[] = $this->frame($at[0], $at[1], ($call['class'] ?? '').($call['type'] ?? '').$call['function']);
            $at = [$call['file'] ?? '', $call['line'] ?? 0];
        }

        $frames[] = $this->frame($at[0], $at[1], '{main}');

        // The latest calls, and behind them only our own: the rest is the same handler chain every time.
        $kept = array_filter($frames, fn (array $frame, int $i): bool => $i < 10 || $frame['in_app'], ARRAY_FILTER_USE_BOTH);

        return array_reverse(array_slice(array_values($kept), 0, self::FRAMES));
    }

    /** @return array{filename: string, lineno: int, function: string, in_app: bool} */
    private function frame(string $file, int $line, string $function): array
    {
        $path = AnonymousText::inPanel($file);
        // Closures and anonymous classes carry the path of their file in their name.
        $function = preg_replace(['/@anonymous\0[^\s:>-]*/', '/\{closure:[^{}]*\}/'], ['@anonymous', '{closure}'], $function) ?? '';

        return [
            'filename' => $path ?? ($file === '' ? '[internal]' : '[outside the panel]'),
            'lineno' => $path === null ? 0 : $line,
            'function' => preg_match('/\A[\w\\\\:>{}@-]{1,200}\z/', $function) === 1 ? $function : '[function]',
            'in_app' => $path !== null && ! str_starts_with($path, 'vendor/'),
        ];
    }
}
