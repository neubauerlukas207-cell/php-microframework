<?php

declare(strict_types=1);

namespace TodoApp\Todo;

use Mikro\Http\HttpException;

/**
 * Validace vstupu pro vytvoření a úpravu úkolu. Všechny chyby se sbírají
 * najednou a vracejí jako 422 s chybou u každého pole.
 */
final readonly class TodoInput
{
    public const MAX_TITLE_LENGTH = 200;

    private const FIELDS = ['title', 'completed'];

    private function __construct(
        public ?string $title,
        public ?bool $completed,
    ) {
    }

    public static function forCreate(mixed $body): self
    {
        return self::parse($body, partial: false);
    }

    public static function forUpdate(mixed $body): self
    {
        return self::parse($body, partial: true);
    }

    private static function parse(mixed $body, bool $partial): self
    {
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            throw HttpException::validation(['body' => 'Body must be a JSON object']);
        }

        $errors = [];
        foreach (array_keys($body) as $field) {
            if (!in_array($field, self::FIELDS, true)) {
                $errors[(string) $field] = 'Unknown field';
            }
        }

        $title = null;
        if (array_key_exists('title', $body)) {
            $value = $body['title'];
            if (!is_string($value)) {
                $errors['title'] = 'Title must be a string';
            } else {
                $title = trim($value);
                $length = mb_strlen($title);
                if ($length === 0) {
                    $errors['title'] = 'Title must not be empty';
                } elseif ($length > self::MAX_TITLE_LENGTH) {
                    $errors['title'] = sprintf('Title must be at most %d characters', self::MAX_TITLE_LENGTH);
                }
            }
        } elseif (!$partial) {
            $errors['title'] = 'Title is required';
        }

        $completed = null;
        if (array_key_exists('completed', $body)) {
            if (is_bool($body['completed'])) {
                $completed = $body['completed'];
            } else {
                $errors['completed'] = 'Completed must be a boolean';
            }
        }

        if ($partial && $errors === [] && $title === null && $completed === null) {
            $errors['body'] = 'Nothing to update – send title and/or completed';
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        return new self($title, $completed);
    }
}
