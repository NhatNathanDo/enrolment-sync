<?php

declare(strict_types=1);

namespace App\Import;

final readonly class ImportSummary
{
    public function __construct(
        public int $total,
        public int $create,
        public int $update,
        public int $unchanged,
        public int $skip,
        public int $conflict,
        public bool $applied,
    ) {
    }

    /**
     * @return array<string, int|bool>
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'create' => $this->create,
            'update' => $this->update,
            'unchanged' => $this->unchanged,
            'skip' => $this->skip,
            'conflict' => $this->conflict,
            'applied' => $this->applied,
        ];
    }
}
