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
        // A symlinked .env (shared between deploys) keeps its link: the file it points to is changed.
        $path = realpath($this->path) ?: $this->path;

        $content = @file_get_contents($path);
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

        $replaced = $this->replace($path, $content);

        // Written in place only when a new file could not take its place with the same owner,
        // group and permissions.
        return $replaced ?? @file_put_contents($path, $content, LOCK_EX) === strlen($content);
    }

    /**
     * Writes a new file next to it and renames it over the old one, so a failed write (a full
     * disk, say) never leaves a truncated .env behind.
     *
     * @return bool|null whether it was written; null when this cannot be done here
     */
    private function replace(string $path, string $content): ?bool
    {
        $owner = @fileowner($path);
        $group = @filegroup($path);
        $perms = @fileperms($path);
        if ($owner === false || $group === false || $perms === false) {
            return null;
        }
        if (function_exists('posix_geteuid')) {
            // A renamed file belongs to whoever runs this: only do it when that is the owner.
            if ($owner !== posix_geteuid()) {
                return null;
            }
        } elseif (DIRECTORY_SEPARATOR !== '\\') {
            return null;
        }

        $tmp = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';
        $handle = @fopen($tmp, 'x');
        if ($handle === false) {
            return null;
        }
        fclose($handle);

        // Permissions and group are set while the file is still empty: the key is never
        // readable by anyone who could not read the old file.
        if (! @chmod($tmp, $perms & 0777)
            || (function_exists('posix_getegid') && $group !== posix_getegid() && ! @chgrp($tmp, $group))) {
            @unlink($tmp);

            return null;
        }

        if (@file_put_contents($tmp, $content) !== strlen($content) || ! @rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }
}
