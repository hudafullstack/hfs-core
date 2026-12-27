<?php

namespace App\Services\CrashReports;

/**
 * The words an error text may keep: those that occur in the messages of the programs a panel uses (PHP and
 * its packages, SQLite, MariaDB, MySQL, PostgreSQL, Redis, nginx, apt, systemd, Docker, git and others).
 *
 * The other way round, taking out what looks private, can't be complete: `chpasswd: (user schmidt) …` looks
 * like any sentence. So a word that is not in the list goes, whatever it is. The list has no names of
 * people, places or firms, and only the abbreviations of two letters that everybody uses.
 */
class HarmlessWords
{
    /** @var array<string, true>|null */
    private ?array $words = null;

    /** Whether every part of the word is known: `BIO_new_file`, `getSize` and `sha256` are three, two and one. */
    public function knows(string $word): bool
    {
        // Letters outside a to z are in no message of these programs.
        if (preg_match('/\A[\w]+\z/', $word) !== 1 || strlen((string) preg_replace('/\D+/', '', $word)) > 5) {
            return false;
        }

        // MariaDB is one, although Maria alone would be a person.
        if (isset($this->words()[strtolower($word)])) {
            return true;
        }

        preg_match_all('/[A-Z]+(?![a-z])|[A-Z]?[a-z]+/', $word, $parts);
        // `x86_64` has one letter alone; `x7k2p9q4` could be a password.
        $letters = 0;

        foreach ($parts[0] as $part) {
            if (strlen($part) === 1 ? ++$letters > 2 : ! isset($this->words()[strtolower($part)])) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, true> */
    private function words(): array
    {
        return $this->words ??= array_fill_keys(
            preg_split('/\s+/', (string) file_get_contents(resource_path('crash-reports/words.txt')), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            true,
        );
    }
}
