<?php

namespace App\Tests\Support\Session;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;

final class RetryingMockFileSessionStorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tt-session-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    public function testSavedDataIsReadByTheNextRequest(): void
    {
        $id = $this->saveWith(new RetryingMockFileSessionStorage($this->dir), ['csrf' => 'token']);

        self::assertSame('token', $this->load($id)->get('csrf'));
        self::assertSame([$id . '.mocksess'], $this->files());
    }

    public function testARenameRefusedForAWhileIsRetried(): void
    {
        // Windows refuses to replace a file another process (virus scanner, indexer) has open for a moment
        $storage = new class($this->dir) extends RetryingMockFileSessionStorage {
            public int $calls = 0;

            protected function rename(string $from, string $to): bool
            {
                return ++$this->calls > 3 && parent::rename($from, $to);
            }
        };

        $id = $this->saveWith($storage, ['csrf' => 'token']);

        self::assertSame(4, $storage->calls);
        self::assertSame('token', $this->load($id)->get('csrf'));
        self::assertSame([$id . '.mocksess'], $this->files());
    }

    public function testARenameThatKeepsFailingIsNotSilentlyLost(): void
    {
        $storage = new class($this->dir) extends RetryingMockFileSessionStorage {
            protected function rename(string $from, string $to): bool
            {
                return false;
            }
        };

        try {
            $this->saveWith($storage, ['csrf' => 'token']);
            self::fail('The failed save must not pass silently.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Could not replace the session file', $e->getMessage());
        }
        self::assertSame([], $this->files(), 'The temporary file is removed.');
    }

    public function testAnEmptySessionRemovesItsFile(): void
    {
        $id = $this->saveWith(new RetryingMockFileSessionStorage($this->dir), ['csrf' => 'token']);

        $storage = $this->storageFor($id);
        $storage->getBag('attributes')->clear();
        $storage->save();

        self::assertSame([], $this->files());
    }

    public function testAnEmptySessionWhoseFileVanishesWhileDeletingSavesQuietly(): void
    {
        // Like upstream, which ignores a failed delete: a file that is gone counts as deleted
        $id = $this->saveWith(new RetryingMockFileSessionStorage($this->dir), ['csrf' => 'token']);

        $storage = new class($this->dir) extends RetryingMockFileSessionStorage {
            public int $calls = 0;

            protected function delete(string $path): bool
            {
                ++$this->calls;
                unlink($path);

                return false;
            }
        };
        $storage->registerBag(new AttributeBag());
        $storage->setId($id);
        $storage->start();
        $storage->getBag('attributes')->clear();
        $storage->save();

        self::assertSame(1, $storage->calls);
        self::assertSame([], $this->files());
    }

    public function testADeleteThatKeepsFailingIsNotSilentlyIgnored(): void
    {
        $id = $this->saveWith(new RetryingMockFileSessionStorage($this->dir), ['csrf' => 'token']);

        $storage = new class($this->dir) extends RetryingMockFileSessionStorage {
            protected function delete(string $path): bool
            {
                return false;
            }
        };
        $storage->registerBag(new AttributeBag());
        $storage->setId($id);
        $storage->start();
        $storage->getBag('attributes')->clear();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not delete the session file');
        $storage->save();
    }

    /**
     * @param array<string, string> $attributes
     */
    private function saveWith(RetryingMockFileSessionStorage $storage, array $attributes): string
    {
        $storage->registerBag(new AttributeBag());
        $storage->start();
        foreach ($attributes as $name => $value) {
            $storage->getBag('attributes')->set($name, $value);
        }
        $storage->save();

        return $storage->getId();
    }

    private function storageFor(string $id): RetryingMockFileSessionStorage
    {
        $storage = new RetryingMockFileSessionStorage($this->dir);
        $storage->registerBag(new AttributeBag());
        $storage->setId($id);
        $storage->start();

        return $storage;
    }

    private function load(string $id): AttributeBag
    {
        $bag = $this->storageFor($id)->getBag('attributes');
        self::assertInstanceOf(AttributeBag::class, $bag);

        return $bag;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(array_map(basename(...), glob($this->dir . '/*') ?: []));
    }
}
