<?php
declare(strict_types = 1);

namespace App\Admin\Denormalisation;

/**
 * What a denormalisation pass changed.
 *
 * Every step reports the number of rows whose stored values were actually
 * different from the computed ones - not the number of rows examined. That
 * distinction is the whole point: a correct incremental write leaves nothing
 * for the next full rebuild to do, so `admin:rebuild-denormalised` printing a
 * total of 0 is the proof that the incremental path is right. If it ever
 * prints a non-zero total on a catalogue nothing has touched, the incremental
 * path has a hole in it and this says which step.
 */
class DenormalisationReport
{
    /** @var array<string, int> */
    private $steps = [];

    /** @var int */
    private $entitiesInScope = 0;

    public function record(string $step, int $rowsChanged): void
    {
        $this->steps[$step] = ($this->steps[$step] ?? 0) + $rowsChanged;
    }

    public function setEntitiesInScope(int $count): void
    {
        $this->entitiesInScope = $count;
    }

    public function getEntitiesInScope(): int
    {
        return $this->entitiesInScope;
    }

    /** @return array<string, int> */
    public function getSteps(): array
    {
        return $this->steps;
    }

    public function getTotalChanged(): int
    {
        return (int) array_sum($this->steps);
    }

    public function isNoOp(): bool
    {
        return $this->getTotalChanged() === 0;
    }

    public function merge(self $other): void
    {
        foreach ($other->getSteps() as $step => $count) {
            $this->record($step, $count);
        }
        $this->entitiesInScope = max($this->entitiesInScope, $other->getEntitiesInScope());
    }
}
