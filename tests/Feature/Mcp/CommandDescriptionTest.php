<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use PHPolygon\Editor\Command\CommandInterface;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\Command\Meta\CommandDescriber;
use PHPolygon\Editor\Command\SaveTerrainCommand;
use PHPolygon\Editor\Terrain\TerrainDocument;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Guards command discovery against drift: every registered command must describe
 * itself, and the declared arguments must be exactly the ones its code reads.
 */
class CommandDescriptionTest extends TestCase
{
    /**
     * @return array<string, class-string<CommandInterface>>
     */
    private function commands(): array
    {
        $bus = app(EditorCommandBus::class);
        $commands = [];
        foreach ($bus->getRegisteredCommands() as $name) {
            $class = $bus->getCommandClass($name);
            $this->assertNotNull($class);
            $commands[$name] = $class;
        }

        return $commands;
    }

    public function test_every_registered_command_can_be_described(): void
    {
        $describer = new CommandDescriber;
        $commands = $this->commands();
        $this->assertNotEmpty($commands);

        foreach ($commands as $name => $class) {
            $entry = $describer->describe($name, $class);

            $this->assertNotSame('', $entry['group'], $name);
            $this->assertNotSame('', $entry['description'], $name);
            $names = array_column($entry['arguments'], 'name');
            $this->assertSame(array_values(array_unique($names)), $names, "{$name} declares an argument twice");
            // Unsupported type names only surface when a value is checked.
            foreach ($entry['arguments'] as $argument) {
                $describer->validate($class, [$argument['name'] => 1.5]);
            }
        }
    }

    public function test_declared_arguments_match_the_arguments_the_code_reads(): void
    {
        $describer = new CommandDescriber;

        foreach ($this->commands() as $name => $class) {
            $declared = array_map(static fn ($arg): string => $arg->name, $describer->args($class));
            $read = $this->argumentsReadBy($class);
            sort($declared);
            sort($read);

            $this->assertSame($read, $declared, "#[Arg] attributes of '{$name}' differ from what {$class} reads");
        }
    }

    /**
     * Argument keys found in the command's source. An access style this does not
     * recognise fails the test instead of being skipped silently.
     *
     * @param  class-string  $class
     * @return list<string>
     */
    private function argumentsReadBy(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $source = (string) file_get_contents((string) $reflection->getFileName());
        $source = substr($source, (int) strpos($source, "\nclass "));

        preg_match_all('/\$this->args\[\'(\w+)\'\]/', $source, $direct);
        preg_match_all('/(?:->(?:stringArg|intArg|floatArg)|\$num)\(\'(\w+)\'/', $source, $helpers);
        $keys = [...$direct[1], ...$helpers[1]];

        // `$this->args[$key]` is only legitimate inside the helpers above.
        $unrecognised = (string) preg_replace('/\$this->args\[(\'\w+\'|\$key|\$k)\]/', '', $source);
        if ($class === SaveTerrainCommand::class) {
            // Hands the whole array to the terrain document parser.
            $unrecognised = str_replace('+ $this->args,', ',', $unrecognised);
            $parser = new ReflectionMethod(TerrainDocument::class, 'fromArray');
            $lines = file((string) $parser->getFileName()) ?: [];
            $body = implode('', array_slice(
                $lines,
                $parser->getStartLine() - 1,
                $parser->getEndLine() - $parser->getStartLine() + 1,
            ));
            preg_match_all('/\$data\[\'(\w+)\'\]/', $body, $parsed);
            // `version` is part of what load_terrain returns, so a round trip sends it.
            $keys = [...$keys, ...$parsed[1], 'version'];
        }

        $this->assertDoesNotMatchRegularExpression(
            '/\$this->args(?!\s*=)/',
            $unrecognised,
            "{$class} reads its arguments in a way this test cannot follow",
        );

        return array_values(array_unique($keys));
    }
}
