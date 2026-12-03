<?php

namespace App\Tests\Support\Session;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * Replaces the framework's session.storage.factory.mock_file in the test environment (config/services.yaml).
 */
final readonly class RetryingMockFileSessionStorageFactory implements SessionStorageFactoryInterface
{
    public function __construct(
        private ?string $savePath = null,
        private string $name = 'MOCKSESSID',
        private ?MetadataBag $metaBag = null,
    ) {
    }

    public function createStorage(?Request $request): SessionStorageInterface
    {
        return new RetryingMockFileSessionStorage($this->savePath, $this->name, $this->metaBag);
    }
}
