<?php

declare(strict_types=1);

namespace Blueraiz\Integrati\Manifest;

/**
 * A JSON Schema made from a class's public typed properties (constructor-promoted ones included),
 * as json_encode() writes them. #[Description] on the class and properties is kept.
 */
final class Schema
{
    /** @return array<string, mixed> */
    public static function for(string $class): array
    {
        return self::object(new \ReflectionClass($class), []);
    }

    /**
     * @param array<string, true> $seen Classes being described, to stop on cycles.
     * @return array<string, mixed>
     */
    private static function object(\ReflectionClass $class, array $seen): array
    {
        $schema = [];
        if ($description = self::description($class)) {
            $schema['description'] = $description;
        }
        $schema['type'] = 'object';
        if (isset($seen[$class->getName()])) {
            return $schema;
        }
        $seen[$class->getName()] = true;

        $properties = [];
        $required = [];
        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $type = $property->getType();
            $node = self::type($type, $seen);
            $promoted = $property->isPromoted() ? self::parameter($class, $property->getName()) : null;
            $text = self::description($property) ?? ($promoted ? self::description($promoted) : null);
            if ($text !== null) {
                $node = ['description' => $text] + $node;
            }
            $properties[$property->getName()] = $node;
            if ($type !== null && !$type->allowsNull()) {
                $required[] = $property->getName();
            }
        }
        $schema['properties'] = $properties === [] ? new \stdClass() : $properties;
        if ($required !== []) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    /**
     * @param array<string, true> $seen
     * @return array<string, mixed>
     */
    private static function type(?\ReflectionType $type, array $seen): array
    {
        if (!$type instanceof \ReflectionNamedType) {
            return [];
        }
        $name = $type->getName();
        $node = match ($name) {
            'string' => ['type' => 'string'],
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'array' => ['type' => 'array'],
            'DateTimeInterface', 'DateTimeImmutable', 'DateTime' => ['type' => 'string', 'format' => 'date-time'],
            'mixed' => [],
            default => null,
        };
        if ($node === null && enum_exists($name)) {
            $cases = array_map(static fn ($case) => $case instanceof \BackedEnum ? $case->value : $case->name, $name::cases());
            $node = ['type' => is_int($cases[0] ?? null) ? 'integer' : 'string', 'enum' => $cases];
        }
        $node ??= class_exists($name) ? self::object(new \ReflectionClass($name), $seen) : [];
        if ($type->allowsNull() && $name !== 'mixed' && isset($node['type'])) {
            $node['type'] = [$node['type'], 'null'];
        }
        return $node;
    }

    private static function parameter(\ReflectionClass $class, string $name): ?\ReflectionParameter
    {
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === $name) {
                return $parameter;
            }
        }
        return null;
    }

    private static function description(\ReflectionClass|\ReflectionProperty|\ReflectionParameter $target): ?string
    {
        return ($target->getAttributes(Description::class)[0] ?? null)?->newInstance()->text;
    }
}
