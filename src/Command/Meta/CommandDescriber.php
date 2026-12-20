<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command\Meta;

use PHPolygon\Editor\Command\CommandInterface;
use ReflectionAttribute;
use ReflectionClass;
use RuntimeException;

/**
 * Turns the {@see CommandInfo} / {@see Arg} attributes of a command class into
 * discovery data, and validates an argument array against them.
 */
final class CommandDescriber
{
    /**
     * @param  class-string<CommandInterface>  $class
     * @return array{name: string, group: string, description: string, arguments: list<array<string, mixed>>}
     */
    public function describe(string $name, string $class): array
    {
        $attribute = (new ReflectionClass($class))->getAttributes(CommandInfo::class)[0] ?? null;
        if ($attribute === null) {
            throw new RuntimeException("Command '{$name}' ({$class}) has no #[CommandInfo] attribute");
        }
        $info = $attribute->newInstance();

        $arguments = [];
        foreach ($this->args($class) as $arg) {
            $entry = ['name' => $arg->name, 'type' => $arg->type, 'required' => $arg->required];
            if (! $arg->required) {
                $entry['default'] = $arg->default;
            }
            if ($arg->oneOf !== null) {
                $entry['oneOf'] = $arg->oneOf;
            }
            if ($arg->description !== '') {
                $entry['description'] = $arg->description;
            }
            $arguments[] = $entry;
        }

        return [
            'name' => $name,
            'group' => $info->group,
            'description' => $info->description,
            'arguments' => $arguments,
        ];
    }

    /**
     * Compact signature such as `create_entity {name?: string, parent?: string}`.
     * `?` marks optional arguments, `(a OR b)` alternatives of which one is needed.
     *
     * @param  class-string<CommandInterface>  $class
     */
    public function signature(string $name, string $class): string
    {
        $parts = [];
        $groups = [];
        foreach ($this->args($class) as $arg) {
            if ($arg->oneOf !== null) {
                $groups[$arg->oneOf][] = "{$arg->name}: {$arg->type}";

                continue;
            }
            $parts[] = $arg->name.($arg->required ? '' : '?').": {$arg->type}";
        }
        foreach (array_reverse($groups) as $alternatives) {
            array_unshift($parts, '('.implode(' OR ', $alternatives).')');
        }

        return $name.' {'.implode(', ', $parts).'}';
    }

    /**
     * Problems with an argument array; empty when it is acceptable. A null value
     * counts as absent, except for `mixed` arguments where null is a value.
     *
     * @param  class-string<CommandInterface>  $class
     * @param  array<array-key, mixed>  $given
     * @return list<string>
     */
    public function validate(string $class, array $given): array
    {
        $errors = [];
        $known = [];
        $groups = [];
        $satisfied = [];

        foreach ($this->args($class) as $arg) {
            $known[$arg->name] = true;
            $present = array_key_exists($arg->name, $given)
                && ($given[$arg->name] !== null || $arg->type === 'mixed');

            if ($arg->oneOf !== null) {
                $groups[$arg->oneOf][] = $arg->name;
                if ($present) {
                    $satisfied[$arg->oneOf] = true;
                }
            }

            if (! $present) {
                if ($arg->required) {
                    $errors[] = "missing required argument '{$arg->name}'";
                }
            } elseif (! $this->matches($arg->type, $given[$arg->name])) {
                $errors[] = "argument '{$arg->name}' must be of type {$arg->type}, got ".get_debug_type($given[$arg->name]);
            }
        }

        foreach ($groups as $label => $names) {
            if (! isset($satisfied[$label])) {
                $errors[] = "one of '".implode("', '", $names)."' is required";
            }
        }

        foreach (array_keys($given) as $key) {
            if (! isset($known[$key])) {
                $errors[] = "unknown argument '{$key}'";
            }
        }

        return $errors;
    }

    /**
     * @param  class-string<CommandInterface>  $class
     * @return list<Arg>
     */
    public function args(string $class): array
    {
        return array_values(array_map(
            static fn (ReflectionAttribute $attribute): Arg => $attribute->newInstance(),
            (new ReflectionClass($class))->getAttributes(Arg::class),
        ));
    }

    private function matches(string $type, mixed $value): bool
    {
        foreach (explode('|', $type) as $single) {
            $ok = match ($single) {
                'string' => is_string($value),
                'int', 'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
                'bool' => is_bool($value),
                'array' => is_array($value),
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                'mixed' => true,
                default => throw new RuntimeException("Unsupported argument type: {$single}"),
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
