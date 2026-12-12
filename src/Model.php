<?php

declare(strict_types=1);

namespace PHPCensor;

use DateTime;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function explode;
use function is_a;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function trim;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Model
{
    protected array $data = [];

    protected array $dataTypes = [];

    private array $modified = [];

    public function __construct(
        protected StoreRegistry $storeRegistry,
        array $initialData = [],
    ) {
        $this->dataTypes['id'] ??= 'integer';

        foreach ($initialData as $column => $value) {
            $this->setDataItem($column, $this->castToDataType($this->getDataType($column), $value));
        }
    }

    public function getDataType(string $column): string
    {
        return $this->dataTypes[$column] ?? 'string';
    }

    protected function getDataItem(string $column, $defaultValue = null)
    {
        return $this->castToDataType($this->getDataType($column), $this->data[$column] ?? $defaultValue);
    }

    protected function setDataItem(string $column, $value): bool
    {
        // Compares the stored value with the new one only to detect changes; this is not a secret comparison.
        /** @psalm-suppress TaintedInput */
        if (!array_key_exists($column, $this->data) || $this->data[$column] === $value) {
            return false;
        }

        $this->data[$column] = $value;
        $this->modified[$column] = $column;

        return true;
    }

    public function getDataArray(): array
    {
        return $this->data;
    }

    public function getModified(): array
    {
        return $this->modified;
    }

    private function castToDataType(string $type, $value)
    {
        if (null === $value) {
            return null;
        }

        switch ($type) {
            case 'int':
            case 'integer':
                return is_int($value) ? $value : (int) $value;

            case 'bool':
            case 'boolean':
                return is_bool($value) ? $value : (bool) $value;

            case 'float':
                return is_float($value) ? $value : (float) $value;

            case 'array':
                return is_array($value) ? $value : json_decode((string) $value, true);

            case 'datetime':
                if (is_a($value, DateTime::class)) {
                    return $value;
                }
                try {
                    return new DateTime($value);
                } catch (Throwable) {
                    return null;
                }

            case 'newline':
                if (!is_string($value)) {
                    return $value;
                }

                return array_values(
                    array_filter(
                        array_map(
                            trim(...),
                            explode("\n", $value)
                        )
                    )
                );

            default:
                return $value;
        }
    }

    public function getId(): ?int
    {
        return $this->getDataItem('id');
    }

    public function setId(?int $value): bool
    {
        return $this->setDataItem('id', $value);
    }
}
