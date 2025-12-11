<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\ServiceInterfaceEnforcer;

final class ServiceInterfaceEnforcerConfig
{
    private static array $suppressedInterfaces = [];

    public static function init(\SimpleXMLElement|null $config): void
    {
        if (null === $config) {
            return;
        }

        if (!isset($config->config->suppress->class)) {
            return;
        }

        foreach ($config->config->suppress->class as $classNode) {
            $name = (string) $classNode['name'];

            if ('' === $name) {
                continue;
            }

            self::$suppressedInterfaces[] = \ltrim($name, '\\');
        }
    }

    public static function getSuppressedInterfaces(): array
    {
        return self::$suppressedInterfaces;
    }

    public static function filterUnsuppressedInterfaces(array $interfaces): array
    {
        if ([] === self::$suppressedInterfaces || [] === $interfaces) {
            return $interfaces;
        }

        return \array_filter(
            $interfaces,
            fn (string $fqcn) => \in_array(\ltrim($fqcn, '\\'), self::$suppressedInterfaces, true),
        );
    }

    public static function filterSuppressedInterfaces(array $interfaces): array
    {
        if ([] === self::$suppressedInterfaces || [] === $interfaces) {
            return $interfaces;
        }

        return \array_filter(
            $interfaces,
            fn (string $fqcn) => !\in_array(\ltrim($fqcn, '\\'), self::$suppressedInterfaces, true),
        );
    }
}
