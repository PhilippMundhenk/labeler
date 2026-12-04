<?php

declare(strict_types=1);

namespace Labeler;

/**
 * Settings the interface changes itself (the setup assistant), in settings.json in the data
 * folder, readable only by the service. Config takes `printers` and `password` from here when
 * config.php and the environment leave them empty; the assistant keeps the computers it set up
 * under `hosts`.
 */
final class Settings
{
    private string $file;

    public function __construct(string $dataDir)
    {
        $this->file = $dataDir === '' ? '' : rtrim($dataDir, '/\\') . '/settings.json';
    }

    public function enabled(): bool
    {
        if ($this->file === '') {
            return false;
        }
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return is_dir($dir) && is_writable($dir);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->file === '' || !is_file($this->file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->file), true);
        return is_array($data) ? $data : [];
    }

    /** @return mixed */
    public function get(string $key, $default = null)
    {
        return $this->all()[$key] ?? $default;
    }

    /**
     * Changes settings under a lock: `$change` gets all settings and returns them changed.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function update(callable $change): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            return false;
        }
        flock($lock, LOCK_EX);
        try {
            $data = $change($this->all());
            $tmp = $this->file . '.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
                return false;
            }
            chmod($tmp, 0600);
            return rename($tmp, $this->file);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
