<?php

declare(strict_types=1);

namespace Vortos\Cqrs\Validation;

use Psr\Container\ContainerInterface;
use Symfony\Component\Validator\ContainerConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SymfonyValidatorFactory
{
    /**
     * @param ContainerInterface|null $validators constraint validators that are services, by class
     *        name, so a validator can be given what it needs (a repository, a DNS check). Any other
     *        validator is still created with `new`, as before.
     */
    public static function create(?ContainerInterface $validators = null): ValidatorInterface
    {
        $builder = Validation::createValidatorBuilder()->enableAttributeMapping();
        if ($validators !== null) {
            $builder->setConstraintValidatorFactory(new ContainerConstraintValidatorFactory($validators));
        }

        return $builder->getValidator();
    }
}
