<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mapping;

use Eyrie\Exception\LogicException;
use Eyrie\Mapping\Converter;
use MongoDB\BSON\ObjectId;

/**
 * What a field holds.
 *
 * @internal
 */
final readonly class FieldType
{
    /** A scalar, a date, an enum, an ObjectId, a value object stored as one value, or free data. */
    public const string VALUE = 'value';
    /** An embedded object. */
    public const string OBJECT = 'object';
    /** Another document, stored as its key. */
    public const string REFERENCE = 'reference';
    public const string LIST = 'list';

    /**
     * @param self::* $kind
     * @param string  $class   the PHP type: the class of an object or of a document, `array` for a list
     * @param ?self   $element the type of the elements of a list
     */
    public function __construct(public string $kind, public string $class, public bool $nullable, public ?self $element = null)
    {
    }

    /** @return class-string the one of an object or of a document */
    public function className(): string
    {
        return class_exists($this->class) ? $this->class : throw new LogicException("{$this->class} is not a class");
    }

    /** The type of the stored value: the one of the key of a reference. */
    public function stored(): self
    {
        return self::REFERENCE === $this->kind ? DocumentMetadata::for($this->className())->key->type : $this;
    }

    /** A value without a field, such as a computed one. */
    public static function value(string $class, bool $nullable = true): self
    {
        return new self(self::VALUE, $class, $nullable);
    }

    /** @return array{self::*, string, bool, array<mixed>|null} for the cache of the closures */
    public function export(): array
    {
        return [$this->kind, $this->class, $this->nullable, $this->element?->export()];
    }

    /** @param array<mixed> $exported */
    public static function import(array $exported): self
    {
        /** @var array{'value'|'object'|'reference'|'list', string, bool, array<mixed>|null} $type see export() */
        $type = $exported;

        return new self($type[0], $type[1], $type[2], null === $type[3] ? null : self::import($type[3]));
    }

    public function optional(): self
    {
        return $this->nullable ? $this : new self($this->kind, $this->class, true, $this->element);
    }

    public function required(): self
    {
        return $this->nullable ? new self($this->kind, $this->class, false, $this->element) : $this;
    }

    public function isNumber(): bool
    {
        return self::VALUE === $this->kind && \in_array($this->class, ['int', 'float', Converter::NUMBER], true);
    }

    /** Whether a query compares it as a whole: free data can hold a list, which MongoDB would search. */
    public function isFree(): bool
    {
        return self::VALUE === $this->kind && \in_array($this->class, ['array', 'mixed'], true);
    }

    public function isDate(): bool
    {
        return self::VALUE === $this->kind && is_a($this->class, \DateTimeInterface::class, true);
    }

    public function isObjectId(): bool
    {
        return ObjectId::class === $this->stored()->class;
    }
}
