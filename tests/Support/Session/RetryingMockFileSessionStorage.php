<?php

namespace App\Tests\Support\Session;

use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;

/**
 * The test session storage (one file per session in var/cache/test/sessions), saving reliably on Windows.
 *
 * MockFileSessionStorage writes a temporary file and renames it over the session file. On Windows the rename
 * fails while another process has the session file open — the virus scanner or search indexer looking at the
 * file written by the previous request — and the failure is only a warning from vendor code, which PHPUnit
 * ignores: the session keeps its old content (e.g. without a CSRF token created on the last page), and a later
 * request of the test fails for no visible reason. This storage retries the rename and throws if it still fails.
 *
 * save() is a copy of MockFileSessionStorage::save() (symfony/http-foundation 8.1) apart from the retried rename and
 * delete (a session file that is already gone counts as deleted, as upstream ignores that): compare it when updating
 * that package. Reading is the parent's and still starts an empty session if the file cannot be read; scanners and
 * indexers open files with read sharing, so that has not been seen to fail.
 */
class RetryingMockFileSessionStorage extends MockFileSessionStorage
{
    private const int ATTEMPTS = 50;
    private const int DELAY_MICROSECONDS = 20_000;

    private readonly string $directory;

    public function __construct(?string $savePath = null, string $name = 'MOCKSESSID', ?MetadataBag $metaBag = null)
    {
        parent::__construct($savePath, $name, $metaBag);
        $this->directory = $savePath ?? sys_get_temp_dir();
    }

    /**
     * Same as MockFileSessionStorage::save(), with a rename and delete that survive a short-lived lock.
     */
    public function save(): void
    {
        if (!$this->started) {
            throw new \RuntimeException('Trying to save a session that was not started yet or was already closed.');
        }

        $data = $this->data;
        foreach ($this->bags as $bag) {
            if (empty($data[$key = $bag->getStorageKey()])) {
                unset($data[$key]);
            }
        }
        if ([$key = $this->metadataBag->getStorageKey()] === array_keys($data)) {
            unset($data[$key]);
        }

        try {
            $path = $this->directory . '/' . $this->id . '.mocksess';
            if ($data) {
                $tmp = $path . bin2hex(random_bytes(6));
                file_put_contents($tmp, serialize($data));
                $this->replace($tmp, $path);
            } elseif (is_file($path)) {
                $this->retry(fn () => $this->delete($path) || !is_file($path), sprintf('delete the session file "%s"', $path));
            }
        } finally {
            $this->data = $data;
        }

        // needed when the session object is reused across requests (see MockFileSessionStorage::save())
        $this->started = false;
    }

    private function replace(string $tmp, string $path): void
    {
        try {
            $this->retry(fn () => $this->rename($tmp, $path), sprintf('replace the session file "%s"', $path));
        } catch (\RuntimeException $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    /**
     * @param callable(): bool $operation
     */
    private function retry(callable $operation, string $what): void
    {
        for ($attempt = 1; !$operation(); ++$attempt) {
            if ($attempt === self::ATTEMPTS) {
                throw new \RuntimeException(sprintf('Could not %s: %s', $what, error_get_last()['message'] ?? 'unknown error'));
            }
            usleep(self::DELAY_MICROSECONDS);
        }
    }

    /**
     * Seam for the tests of this class.
     */
    protected function rename(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    /**
     * Seam for the tests of this class.
     */
    protected function delete(string $path): bool
    {
        return @unlink($path);
    }
}
