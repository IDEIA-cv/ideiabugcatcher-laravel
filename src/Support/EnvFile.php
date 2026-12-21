<?php

namespace IdeiaCv\BugCatcher\Support;

/** Sets values in a .env file without touching its other lines. */
class EnvFile
{
    public function __construct(private string $path)
    {
    }

    public function isWritable(): bool
    {
        return is_file($this->path) && is_readable($this->path) && is_writable($this->path);
    }

    /**
     * Replaces KEY=... where it is, or appends it. Values must need no quoting.
     *
     * @param array<string, string> $values
     */
    public function set(array $values): bool
    {
        $content = @file_get_contents($this->path);
        if ($content === false) {
            return false;
        }

        $eol = strpos($content, "\r\n") !== false ? "\r\n" : "\n";
        foreach ($values as $key => $value) {
            $line = $key.'='.$value;
            $content = (string) preg_replace_callback(
                '/^[ \t]*(?:export[ \t]+)?'.preg_quote($key, '/').'[ \t]*=[^\r\n]*/m',
                static fn () => $line,
                $content,
                -1,
                $count
            );
            if ($count === 0) {
                $content .= ($content === '' || substr($content, -1) === "\n" ? '' : $eol).$line.$eol;
            }
        }

        // Written in place: keeps the file's owner and permissions.
        return @file_put_contents($this->path, $content, LOCK_EX) === strlen($content);
    }
}
