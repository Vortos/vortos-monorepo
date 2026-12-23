<?php

declare(strict_types=1);

namespace Vortos\Pipeline\Model;

final readonly class RunnerSpec
{
    public function __construct(
        public string $label = 'ubuntu-latest',
        public ?string $archHint = null,
        /** Repository variable that, when set, names the runner to use instead of $label. */
        public ?string $overrideVariable = null,
    ) {
        if ($label === '') {
            throw new \InvalidArgumentException('Runner label must be non-empty.');
        }
    }

    /** The `runs-on` value: the label, or an expression that lets the variable replace it. */
    public function runsOn(): string
    {
        return $this->overrideVariable === null
            ? $this->label
            : sprintf("\${{ vars.%s || '%s' }}", $this->overrideVariable, $this->label);
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        $data = ['label' => $this->label];

        if ($this->archHint !== null) {
            $data['arch_hint'] = $this->archHint;
        }

        if ($this->overrideVariable !== null) {
            $data['override_variable'] = $this->overrideVariable;
        }

        return $data;
    }
}
