<?php

declare(strict_types=1);

namespace Labeler;

use InvalidArgumentException;

/**
 * A tar archive (ustar) in memory, for sending files to another computer, which unpacks it
 * with its own tar. Plain PHP: no phar or zip extension needed.
 */
final class Tar
{
    /** @var list<string> */
    private array $blocks = [];

    /** Adds a file; directories in the path are implied (tar creates them). */
    public function add(string $path, string $content, int $mode = 0644): self
    {
        if ($path === '' || $path[0] === '/' || strpos($path, '..') !== false || strlen($path) > 99) {
            throw new InvalidArgumentException("unsuitable path in a tar archive: $path");
        }
        $header = pack(
            'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $path,
            sprintf('%07o', $mode),
            sprintf('%07o', 0),
            sprintf('%07o', 0),
            sprintf('%011o', strlen($content)),
            sprintf('%011o', 1767225600), // a fixed time: the same files give the same archive
            '        ',
            '0',
            '',
            'ustar',
            '00',
            'root',
            'root',
            '',
            '',
            '',
            ''
        );
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($header[$i]);
        }
        $header = substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
        $this->blocks[] = $header . $content . str_repeat("\0", (512 - strlen($content) % 512) % 512);
        return $this;
    }

    /** Adds a file from disk under another name. */
    public function addFile(string $path, string $file): self
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            throw new InvalidArgumentException("cannot read $file");
        }
        return $this->add($path, $content, is_executable($file) ? 0755 : 0644);
    }

    public function bytes(): string
    {
        return implode('', $this->blocks) . str_repeat("\0", 1024);
    }
}
