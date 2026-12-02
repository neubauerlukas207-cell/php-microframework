<?php

declare(strict_types=1);

namespace TodoApp\Todo;

use JsonSerializable;

final readonly class Todo implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $title,
        public bool $completed,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /**
     * @return array{id: int, title: string, completed: bool, createdAt: string, updatedAt: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'completed' => $this->completed,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
