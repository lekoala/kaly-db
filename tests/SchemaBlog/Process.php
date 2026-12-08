<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use RuntimeException;

use function array_pop;
use function end;
use function explode;
use function fclose;
use function getenv;
use function is_resource;
use function is_string;
use function proc_close;
use function proc_open;
use function str_replace;
use function stream_get_contents;

/**
 * Small process runner for development experiments. Sensitive connection
 * values are passed through the child environment, never through argv.
 *
 * @internal
 */
final readonly class Process
{
    /**
     * @param array<string,string> $environment
     * @return array{int,list<string>}
     */
    public static function run(string $command, array $environment = []): array
    {
        $inherited = getenv();
        foreach ($environment as $name => $value) {
            $inherited[$name] = $value;
        }

        $pipes = [];
        $process = proc_open($command . ' 2>&1', [1 => ['pipe', 'w']], $pipes, null, $inherited);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start process: ' . $command);
        }
        $pipe = $pipes[1] ?? null;
        if (!is_resource($pipe)) {
            proc_close($process);
            throw new RuntimeException('Cannot capture process output: ' . $command);
        }

        $output = stream_get_contents($pipe);
        fclose($pipe);
        $exit = proc_close($process);
        if (!is_string($output)) {
            throw new RuntimeException('Cannot read process output: ' . $command);
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $output));
        if (end($lines) === '') {
            array_pop($lines);
        }

        return [$exit, $lines];
    }
}
