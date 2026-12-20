<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\CommandIsolation;
use RuntimeException;

class EditorCommandBus
{
    /** @var array<string, class-string<CommandInterface>> */
    private array $commands = [];

    public function __construct(
        private readonly EditorContext $context,
        private readonly ?CommandIsolation $isolation = null,
    ) {}

    /**
     * @param  class-string<CommandInterface>  $commandClass
     */
    public function register(string $name, string $commandClass): void
    {
        $this->commands[$name] = $commandClass;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function dispatch(string $name, array $args = []): array
    {
        if (! isset($this->commands[$name])) {
            throw new RuntimeException($this->unknownCommandMessage($name));
        }

        if ($this->isolation?->required($name, $this->context)) {
            return $this->isolation->dispatch($name, $args, $this->context);
        }

        $class = $this->commands[$name];
        $command = new $class($args);
        try {
            return $command->execute($this->context);
        } finally {
            // Flush in-memory scene state to the persistence hook so the
            // next HTTP request rebuilds the same SceneDocument. Cheap
            // no-op when no persistence hook is wired.
            if ($this->context->activeDocument !== null) {
                $this->context->persistActiveDocument();
            }
        }
    }

    /** @return class-string<CommandInterface>|null */
    public function getCommandClass(string $name): ?string
    {
        return $this->commands[$name] ?? null;
    }

    public function unknownCommandMessage(string $name): string
    {
        $close = $this->suggest($name);

        return "Unknown editor command: {$name}"
            .($close === [] ? '' : '. Did you mean: '.implode(', ', $close).'?');
    }

    /**
     * Registered commands that look like a mistyped or guessed name: a small
     * edit distance, or the same words in another order or number
     * (`scene_list`, `list_scene`).
     *
     * @return list<string>
     */
    public function suggest(string $name, int $limit = 3): array
    {
        $words = static function (string $value): array {
            $snake = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $value);
            $parts = array_map(
                static fn (string $word): string => rtrim($word, 's'),
                preg_split('/[^a-z0-9]+/', strtolower($snake), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            );
            sort($parts);

            return $parts;
        };

        $wanted = $words($name);
        $needle = strtolower($name);
        $scores = [];
        foreach (array_keys($this->commands) as $candidate) {
            $distance = levenshtein($needle, $candidate);
            if ($words($candidate) === $wanted) {
                $scores[$candidate] = 0;
            } elseif ($distance <= max(2, intdiv(strlen($needle), 3))) {
                $scores[$candidate] = $distance;
            }
        }
        asort($scores);

        return array_slice(array_keys($scores), 0, $limit);
    }

    /** @return list<string> */
    public function getRegisteredCommands(): array
    {
        return array_keys($this->commands);
    }
}
