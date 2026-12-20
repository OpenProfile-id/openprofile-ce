<?php

declare(strict_types=1);

namespace App\Service;

final class HandlePolicy
{
    /** @var list<string> */
    private readonly array $reserved;

    public function __construct(?string $reservedHandlesFile = null)
    {
        $file = $reservedHandlesFile ?? dirname(__DIR__, 2).'/config/reserved_handles.json';
        $contents = @file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException('The reserved username configuration could not be read.');
        }
        try {
            $names = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException('The reserved username configuration must contain valid JSON.', previous: $error);
        }
        if (!is_array($names) || $names === []) {
            throw new \RuntimeException('The reserved username configuration must contain a nonempty array of names.');
        }

        $normalized = [];
        foreach ($names as $name) {
            if (!is_string($name)) {
                throw new \RuntimeException('Every reserved username must be a string.');
            }
            $name = $this->normalize($name);
            // Short operator-defined names may be reserved even though
            // newly registered profile handles require at least three letters.
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,28}[a-z0-9])?$/', $name) !== 1) {
                throw new \RuntimeException('Reserved usernames must contain 1–30 letters, numbers or hyphens and start and end with a letter or number.');
            }
            $normalized[] = $name;
        }
        $this->reserved = array_values(array_unique($normalized));
    }

    /** @return list<string> */
    public function reservedNames(): array
    {
        return $this->reserved;
    }

    public function normalize(string $handle): string
    {
        return mb_strtolower(trim($handle));
    }

    public function isValid(string $handle, ?string $currentHandle = null): bool
    {
        return $this->error($handle, $currentHandle) === null;
    }

    /** $currentHandle must come from the persisted profile, never request data. */
    public function error(string $handle, ?string $currentHandle = null): ?string
    {
        $handle = $this->normalize($handle);
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/', $handle) !== 1) {
            return 'Use 3–30 lowercase letters, numbers or hyphens. Start and end with a letter or number.';
        }
        if (in_array($handle, $this->reserved, true)
            && ($currentHandle === null || $handle !== $this->normalize($currentHandle))) {
            return 'This username is reserved for OpenProfile.';
        }
        return null;
    }
}
