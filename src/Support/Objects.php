<?php

namespace Ominity\Laravel\Support;

use Ominity\Api\Client\Resource;

/**
 * Turns API answers into the plain objects the Blade views read (`$field->css->classes`, `$item->target->href`).
 *
 * ominity-api-php 2.0 returns generic {@see Resource} objects whose nested values are arrays; the package's views and
 * page components were written against objects, so data meant for views goes through here.
 */
final class Objects
{
    /**
     * Associative arrays become `stdClass`, lists stay lists, a resource becomes its fields.
     */
    public static function from(mixed $value): mixed
    {
        if ($value instanceof Resource) {
            $value = $value->toArray();
        }

        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        if ($value !== [] && array_is_list($value)) {
            return array_map(self::from(...), $value);
        }

        $object = new \stdClass;
        foreach ($value as $key => $item) {
            $object->{$key} = self::from($item);
        }

        return $object;
    }

    /**
     * Like {@see from()}, but always an object (an empty list becomes an empty object).
     */
    public static function object(mixed $value): \stdClass
    {
        $object = self::from($value ?? []);

        return $object instanceof \stdClass ? $object : new \stdClass;
    }

    /**
     * The fields of a resource, array or object as an array.
     *
     * @return array<string, mixed>
     */
    public static function toArray(mixed $value): array
    {
        if ($value instanceof Resource) {
            return $value->toArray();
        }

        if (is_object($value)) {
            return json_decode((string) json_encode($value), true) ?: [];
        }

        return is_array($value) ? $value : [];
    }
}
