<?php

declare(strict_types=1);

namespace Vortos\Pipeline\Model;

/**
 * The repository variables that may move a group of jobs to another runner without a commit.
 *
 * A group whose variable is unset runs on its hosted runner. Naming one here is what lets an app send its
 * checks to its own machine, or the whole pipeline when the hosted minutes run out: the jobs, their order,
 * their gates and their identity stay the same, and only the machine differs.
 */
final readonly class RunnerVariables
{
    public function __construct(
        /** Tests, static analysis and the other quality jobs. */
        public ?string $checks = null,
        /** The image jobs. The target architecture is emulated when the runner's differs. */
        public ?string $build = null,
        /** The deploy job. */
        public ?string $deploy = null,
    ) {
        foreach ([$checks, $build, $deploy] as $name) {
            // GitHub reserves the GITHUB_ prefix, and the name is written into an expression.
            if ($name !== null && (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1 || str_starts_with($name, 'GITHUB_'))) {
                throw new \InvalidArgumentException(sprintf('Not a usable repository variable name: "%s".', $name));
            }
        }
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter(
            ['build' => $this->build, 'checks' => $this->checks, 'deploy' => $this->deploy],
            static fn (?string $name): bool => $name !== null,
        );
    }
}
