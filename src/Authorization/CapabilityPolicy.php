<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Authorization;

use InvalidArgumentException;

/**
 * Configurable role/capability policy.
 *
 * No user IDs, staff names, or installation-specific role assignments belong
 * in this class. Resolve the actor in the host application and pass role names.
 */
final readonly class CapabilityPolicy
{
    /** @param array<string, list<string>> $roleCapabilities */
    public function __construct(private array $roleCapabilities)
    {
        foreach ($roleCapabilities as $role => $capabilities) {
            if (!is_string($role) || trim($role) === '' || !is_array($capabilities)) {
                throw new InvalidArgumentException('Roles must map to lists of capability names.');
            }
            foreach ($capabilities as $capability) {
                if (!is_string($capability) || trim($capability) === '') {
                    throw new InvalidArgumentException('Capability names must be non-empty strings.');
                }
            }
        }
    }

    public function allows(string $role, string $capability): bool
    {
        return in_array($capability, $this->roleCapabilities[$role] ?? [], true);
    }

    /** @return list<string> */
    public function capabilitiesFor(string $role): array
    {
        return array_values(array_unique($this->roleCapabilities[$role] ?? []));
    }
}