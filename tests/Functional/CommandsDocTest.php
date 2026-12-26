<?php

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * docs/commands.md cite chaque commande de l'application et chacune de ses options, et aucun document n'en cite une qui
 * n'existe pas.
 */
final class CommandsDocTest extends KernelTestCase
{
    private const DOCUMENTS = ['docs/commands.md', 'docs/courses-module-setup.md', 'docs/installation-raspberry-pi.md', 'README.md'];

    public function testEveryCommandAndOptionIsListed(): void
    {
        $listed = [];
        $current = null;
        $text = $this->read('docs/commands.md');
        $start = strpos($text, "Toutes les commandes et leurs options\n");
        self::assertNotFalse($start);
        foreach (explode("\n", substr($text, $start)) as $line) {
            if (preg_match('/^(app:[a-z0-9:-]+)((?: <[a-z]+>)*) : /', $line, $match) === 1) {
                $current = $match[1];
                $listed[$current] = array_values(array_filter(explode(' ', $match[2])));
            } elseif ($current !== null && preg_match('/^  (--[a-z0-9-]+=?)/', $line, $match) === 1) {
                $listed[$current][] = $match[1];
            }
        }
        $real = [];
        foreach ($this->commands() as $name => $command) {
            $real[$name] = [
                ...array_map(static fn (string $argument): string => '<' . $argument . '>', array_keys($command->getDefinition()->getArguments())),
                ...array_values(array_map(static fn ($option): string => '--' . $option->getName() . ($option->acceptValue() ? '=' : ''), $command->getDefinition()->getOptions())),
            ];
        }
        ksort($listed);
        ksort($real);
        self::assertGreaterThan(25, count($real));
        self::assertSame($real, $listed, 'La liste « Toutes les commandes et leurs options » de docs/commands.md ne suit pas les commandes.');
    }

    public function testTheDocumentsOnlyShowCommandsAndOptionsThatExist(): void
    {
        $commands = $this->commands();
        $checked = 0;
        foreach (self::DOCUMENTS as $document) {
            preg_match_all('/bin\/console (app:[a-z0-9:-]+)([^\n`|>]*)/', $this->read($document), $found, PREG_SET_ORDER);
            foreach ($found as [$example, $name, $rest]) {
                self::assertArrayHasKey($name, $commands, $document . ' : ' . $example);
                preg_match_all('/(?<=\s)--([a-z0-9-]+)/', $rest, $options);
                foreach (array_diff($options[1], ['env', 'quiet', 'help', 'no-interaction', 'no-debug']) as $option) {
                    self::assertTrue($commands[$name]->getDefinition()->hasOption($option), $document . ' : ' . $example);
                }
                ++$checked;
            }
        }
        self::assertGreaterThan(40, $checked);
    }

    /** @return array<string, Command> */
    private function commands(): array
    {
        return array_filter((new Application(self::bootKernel()))->all('app'), static fn (string $name): bool => str_starts_with($name, 'app:'), ARRAY_FILTER_USE_KEY);
    }

    private function read(string $document): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $document));
    }
}
