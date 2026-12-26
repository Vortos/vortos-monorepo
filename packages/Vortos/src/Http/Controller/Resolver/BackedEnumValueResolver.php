<?php

declare(strict_types=1);

namespace Vortos\Http\Controller\Resolver;

use Vortos\Http\Contract\ArgumentValueResolverInterface;
use Vortos\Http\Exception\NotFoundException;
use Vortos\Http\Request;

final class BackedEnumValueResolver implements ArgumentValueResolverInterface
{
    public function supports(Request $request, \ReflectionParameter $param): bool
    {
        $type = $param->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return false;
        }
        $name = $type->getName();
        return enum_exists($name)
            && (new \ReflectionEnum($name))->isBacked()
            && $request->attributes->has($param->getName());
    }

    public function resolve(Request $request, \ReflectionParameter $param): mixed
    {
        $type = $param->getType();
        assert($type instanceof \ReflectionNamedType);
        $enumClass = $type->getName();
        $raw = $request->attributes->get($param->getName());

        // tryFrom() is a TypeError for a value of another type than the enum's own.
        if ((string) (new \ReflectionEnum($enumClass))->getBackingType() === 'int') {
            $raw = is_int($raw) || (is_string($raw) && preg_match('/^-?[0-9]{1,18}$/', $raw) === 1) ? (int) $raw : null;
        }
        $value = is_scalar($raw) ? $enumClass::tryFrom($raw) : null;

        if ($value === null) {
            // The address names something that is not there: the client's mistake, not a fault here.
            throw new NotFoundException('Not found.');
        }

        return $value;
    }
}
