<?php

declare(strict_types=1);

namespace Vortos\Http\Request;

use Attribute;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;
use Vortos\Http\Request;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Vortos\Cqrs\Validation\ValidationException;
use Vortos\Cqrs\Validation\VortosValidator;
use Vortos\Http\Exception\BadRequestException;

/**
 * Marks a public array property as a typed collection of a specific class.
 *
 * Usage:
 *   #[CastArray(OrderLineDto::class)]
 *   public array $lines = [];
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class CastArray
{
    public function __construct(public readonly string $type) {}
}

/**
 * Base class for HTTP request DTOs.
 *
 * ## Hydration priority (highest → lowest)
 *   1. JSON body          (strict Content-Type: application/json check)
 *   2. Form body
 *   3. Query string
 *   4. Route attributes   (skips _prefixed Symfony internals)
 *
 * ## Hydration strategy
 *   - Constructor params first (supports readonly promoted properties)
 *   - Then remaining public properties
 *   - Unknown keys silently ignored — mass-assignment prevention
 *   - snake_case keys auto-aliased to camelCase properties
 *   - Missing nullable = null, missing non-nullable = left at default
 *
 * ## Type coercion
 *   - Scalars: string (trim + 65535 guard), int, float, bool
 *   - Arrays: pass-through, CSV split, scalar wrap
 *   - Nested RequestDto: recursive hydration
 *   - BackedEnum: tryFrom() with hard error on invalid value
 *   - DateTimeImmutable / DateTimeInterface: ISO 8601 string parsing
 *   - Typed arrays: #[CastArray(SomeDto::class)]
 *   - Union types: null-safe, coerces first non-null named type
 *
 * ## Refusals
 *   What a client sent is the client's mistake, never a 500: a body that is not JSON is a 400, and every
 *   value that is missing or of the wrong kind is reported together in one 422, each under its own path
 *   ("target.round", "lines[2].quantity"), the paths symfony/validator uses.
 *
 * ## Reflection cost
 *   Runs once per request per DTO type — acceptable.
 *   No caching needed at this layer; container handles request lifecycle.
 */
abstract class RequestDto
{
    /**
     * Entry point. Hydrates, coerces, and validates a DTO from the request.
     *
     * @throws ValidationException on constraint violations or coercion errors
     * @throws BadRequestException on malformed JSON body
     */
    final public static function fromRequest(Request $request, VortosValidator $validator): static
    {
        $data     = static::extractData($request);
        $instance = static::instantiate($data);
        $validator->validateOrThrow($instance);

        return $instance;
    }

    /**
     * Instantiate and hydrate from a raw data array.
     * Useful for nested DTO hydration and testing.
     *
     * Not public API — internal use and subclass recursion only.
     *
     * @param string $path where this object sits in the request, '' for the request itself
     */
    protected static function instantiate(array $data, string $path = ''): static
    {
        $reflection  = new ReflectionClass(static::class);
        $constructor = $reflection->getConstructor();
        $handled     = [];

        // Phase 1: constructor params (handles readonly promoted properties)
        $args      = [];
        $refused   = new ConstraintViolationList();
        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $param) {
                $name  = $param->getName();
                $found = self::findValue($name, $data);

                if ($found !== null) {
                    [$value] = $found;
                    try {
                        $args[$name] = self::coerceParam($value, $param, self::pathOf($path, $name));
                    } catch (ValidationException $e) {
                        $refused->addAll($e->getViolations());
                    }
                } elseif ($param->isDefaultValueAvailable()) {
                    $args[$name] = $param->getDefaultValue();
                } elseif ($param->allowsNull()) {
                    $args[$name] = null;
                } else {
                    $refused->addAll(self::makeViolation(self::pathOf($path, $name), 'This field is required.')->getViolations());
                }

                $handled[] = $name;
            }
        }

        // Without its constructor's values there is no instance to put the other properties on, but they are
        // still read, so that everything wrong with the request is said at once.
        $instance = count($refused) === 0 ? $reflection->newInstanceArgs($args) : null;

        // Phase 2: remaining public non-readonly properties
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();

            if (in_array($name, $handled, true) || $property->isReadOnly()) {
                continue;
            }

            $found = self::findValue($name, $data);

            if ($found === null) {
                // Key absent: the declared default stays. One declared without a default would be an Error
                // the first time it is read, so it is null where it may be, and required where it may not.
                if ($property->getType() === null || $property->hasDefaultValue()) {
                    continue;
                }
                if (!$property->getType()->allowsNull()) {
                    $refused->addAll(self::makeViolation(self::pathOf($path, $name), 'This field is required.')->getViolations());
                } elseif ($instance !== null) {
                    $instance->{$name} = null;
                }
                continue;
            }

            [$value] = $found;

            try {
                $value = self::coerceByType($value, $property->getType(), $property, self::pathOf($path, $name));
                if ($instance !== null) {
                    $instance->{$name} = $value;
                }
            } catch (ValidationException $e) {
                $refused->addAll($e->getViolations());
            }
        }

        if ($instance === null || count($refused) > 0) {
            throw new ValidationException($refused);
        }

        return $instance;
    }

    /**
     * Merge all request sources into a flat map.
     * Later sources overwrite earlier ones (priority order).
     *
     * @return array<string, mixed>
     */
    protected static function extractData(Request $request): array
    {
        $data = [];

        // Lowest: route attributes (skip _prefixed Symfony internals)
        foreach ($request->attributes->all() as $key => $value) {
            if (!str_starts_with((string) $key, '_')) {
                $data[(string) $key] = $value;
            }
        }

        foreach ($request->query->all() as $key => $value) {
            $data[$key] = $value;
        }

        foreach ($request->request->all() as $key => $value) {
            $data[$key] = $value;
        }

        // Highest: JSON body — strict Content-Type check
        if (str_contains($request->headers->get('Content-Type', ''), 'application/json')) {
            $content = $request->getContent();
            if ($content !== '') {
                try {
                    $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new BadRequestException('The request body is not valid JSON: ' . $e->getMessage() . '.', $e);
                }
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $value) {
                        $data[$key] = $value;
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Find a value by property name, with automatic snake_case aliasing.
     *
     * Returns [mixed $value] tuple when found, null when absent.
     * Uses array_key_exists — correctly distinguishes absent from explicit null.
     *
     * @return array{0: mixed}|null
     */
    private static function findValue(string $name, array $data): ?array
    {
        if (array_key_exists($name, $data)) {
            return [$data[$name]];
        }

        // camelCase → snake_case alias (e.g. firstName → first_name)
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
        if ($snake !== $name && array_key_exists($snake, $data)) {
            return [$data[$snake]];
        }

        return null;
    }

    /**
     * Coerce a value using a ReflectionParameter (constructor param).
     */
    private static function coerceParam(mixed $value, ReflectionParameter $param, string $path): mixed
    {
        return self::coerceByType($value, $param->getType(), $param, $path);
    }

    /**
     * Core coercion dispatcher. Handles union types, nullables, and all supported types.
     */
    private static function coerceByType(
        mixed $value,
        \ReflectionType|null $type,
        ReflectionProperty|ReflectionParameter $reflector,
        string $path,
    ): mixed {
        if ($type === null) {
            return $value;
        }

        // Union types — find first non-null named type
        if ($type instanceof ReflectionUnionType) {
            if ($value === null && $type->allowsNull()) {
                return null;
            }
            foreach ($type->getTypes() as $t) {
                if ($t instanceof ReflectionNamedType && $t->getName() !== 'null') {
                    $type = $t;
                    break;
                }
            }
        }

        if (!$type instanceof ReflectionNamedType) {
            return $value;
        }

        if ($value === null) {
            if ($type->allowsNull()) {
                return null;
            }
            // An explicit null is no more a value than an absent key; passed on, it is a TypeError and a 500.
            throw self::makeViolation($path, 'This field is required.');
        }

        $typeName = $type->getName();

        // Nested RequestDto — recursive
        if (is_subclass_of($typeName, self::class)) {
            if (!is_array($value)) {
                throw self::makeViolation($path, 'This value must be an object.');
            }
            return $typeName::instantiate($value, $path);
        }

        // BackedEnum
        if (is_subclass_of($typeName, BackedEnum::class)) {
            // tryFrom() is a TypeError for a value of another type than the enum's own.
            $value = (string) (new \ReflectionEnum($typeName))->getBackingType() === 'int'
                ? self::coerceInt($value, $path)
                : self::coerceString($value, $path);
            $enum  = $typeName::tryFrom($value);
            if ($enum === null) {
                throw self::makeViolation($path, 'This value must be one of: ' . implode(', ', array_map(
                    static fn (BackedEnum $case): string => (string) $case->value,
                    $typeName::cases(),
                )) . '.');
            }
            return $enum;
        }

        // DateTimeImmutable / DateTimeInterface
        if ($typeName === DateTimeImmutable::class || is_a($typeName, DateTimeInterface::class, true)) {
            if (!is_string($value) || !self::isText($value)) {
                throw self::makeViolation($path, 'Expected an ISO 8601 date string.');
            }
            $date = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);
            if ($date === false) {
                try {
                    $date = new DateTimeImmutable($value);
                } catch (\Exception) {
                    throw self::makeViolation($path, 'Expected an ISO 8601 date string.');
                }
            }
            return $date;
        }

        // Typed array via #[CastArray]
        if ($typeName === 'array') {
            $castAttrs = $reflector->getAttributes(CastArray::class);
            if (!empty($castAttrs)) {
                if (!is_array($value)) {
                    throw self::makeViolation($path, 'This value must be an array.');
                }
                $innerType = $castAttrs[0]->newInstance()->type;
                if (is_subclass_of($innerType, self::class)) {
                    return self::coerceItems($value, $innerType, $path);
                }
                return self::coerceArray($value, $path);
            }
            return self::coerceArray($value, $path);
        }

        return match ($typeName) {
            'string' => self::coerceString($value, $path),
            'int'    => self::coerceInt($value, $path),
            'float'  => self::coerceFloat($value, $path),
            'bool'   => self::coerceBool($value, $path),
            default  => $value,
        };
    }

    /**
     * @param array<array-key, mixed> $items
     * @param class-string<self>      $type
     *
     * @return array<array-key, self>
     */
    private static function coerceItems(array $items, string $type, string $path): array
    {
        $coerced = [];
        $refused = new ConstraintViolationList();
        foreach ($items as $key => $item) {
            $at = sprintf('%s[%s]', $path, $key);
            try {
                $coerced[$key] = is_array($item) ? $type::instantiate($item, $at) : throw self::makeViolation($at, 'This value must be an object.');
            } catch (ValidationException $e) {
                $refused->addAll($e->getViolations());
            }
        }
        if (count($refused) > 0) {
            throw new ValidationException($refused);
        }

        return $coerced;
    }

    private static function coerceString(mixed $value, string $prop): string
    {
        if (is_array($value) || is_object($value)) {
            throw self::makeViolation($prop, 'This value must be a string, array given.');
        }
        $str = trim((string) $value);
        if (!self::isText($str)) {
            throw self::makeViolation($prop, 'This value has characters that are not text.');
        }
        if (strlen($str) > 65535) {
            throw self::makeViolation($prop, 'This value is too long (max 65535 characters).');
        }
        return $str;
    }

    private static function coerceInt(mixed $value, string $prop): int
    {
        if (!is_scalar($value) || is_bool($value)) {
            throw self::makeViolation($prop, 'This value must be a whole number.');
        }
        if (is_string($value) && !is_numeric($value)) {
            throw self::makeViolation($prop, 'This value must be a whole number.');
        }
        $number = is_string($value) ? $value + 0 : $value;
        // Outside this range the cast is not the number that was sent.
        if (is_float($number) && !($number >= PHP_INT_MIN && $number < -(float) PHP_INT_MIN)) {
            throw self::makeViolation($prop, 'This number is out of range.');
        }
        // 5.0 is five; 5.5 cut to five would be saved as something nobody sent.
        if (is_float($number) && floor($number) !== $number) {
            throw self::makeViolation($prop, 'This value must be a whole number.');
        }
        return intval($number);
    }

    private static function coerceFloat(mixed $value, string $prop): float
    {
        if (!is_scalar($value) || is_bool($value)) {
            throw self::makeViolation($prop, 'This value must be a number.');
        }
        if (is_string($value) && !is_numeric($value)) {
            throw self::makeViolation($prop, 'This value must be a number.');
        }
        $number = floatval($value);
        if (!is_finite($number)) {
            throw self::makeViolation($prop, 'This number is out of range.');
        }
        return $number;
    }

    private static function coerceBool(mixed $value, string $prop): bool
    {
        if (in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($value, [false, 0, '0', 'false', 'no', 'off', ''], true)) {
            return false;
        }
        throw self::makeViolation($prop, 'This value must be a boolean.');
    }

    private static function coerceArray(mixed $value, string $prop): array
    {
        $text = [$value];
        array_walk_recursive($text, static function (mixed $item) use ($prop): void {
            if (is_string($item) && !self::isText($item)) {
                throw self::makeViolation($prop, 'This value has characters that are not text.');
            }
        });
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && str_contains($value, ',')) {
            return array_map('trim', explode(',', $value));
        }
        if (is_scalar($value)) {
            return [$value];
        }
        throw self::makeViolation($prop, 'This value must be an array.');
    }

    /** A NUL byte or broken UTF-8 passes for a string in PHP; a database, a hash or a file name refuses it. */
    private static function isText(string $value): bool
    {
        return !str_contains($value, "\0") && preg_match('//u', $value) === 1;
    }

    private static function pathOf(string $parent, string $name): string
    {
        return $parent === '' ? $name : $parent . '.' . $name;
    }

    private static function makeViolation(string $path, string $message): ValidationException
    {
        $list = new ConstraintViolationList();
        $list->add(new ConstraintViolation($message, $message, [], null, $path, null));
        return new ValidationException($list);
    }
}
